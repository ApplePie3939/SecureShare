<?php

declare(strict_types=1);

function shareReason(array $share): ?string
{
    return match (true) {
        $share['revoked_at'] !== null => 'REVOKED',
        new DateTimeImmutable($share['expires_at']) <= new DateTimeImmutable() => 'EXPIRED',
        $share['download_limit'] !== null && (int) $share['download_count'] >= (int) $share['download_limit'] => 'LIMIT_REACHED',
        default => null,
    };
}

function sharePayload(array $share): array
{
    return [
        'id' => (int) $share['id'],
        'file_id' => (int) $share['file_id'],
        'password_required' => $share['password_hash'] !== null,
        'expires_at' => utcIso($share['expires_at']),
        'download_limit' => $share['download_limit'] === null ? null : (int) $share['download_limit'],
        'download_count' => (int) $share['download_count'],
        'status' => strtolower(shareReason($share) ?? 'ACTIVE'),
        'created_at' => utcIso($share['created_at']),
    ];
}

function assertOwnedFile(PDO $db, int $owner, int $fileId, bool $lock = false): void
{
    $sql = 'SELECT 1 FROM files WHERE id = ? AND owner_id = ?' . ($lock ? ' FOR SHARE' : '');
    if (query($db, $sql, [$fileId, $owner])->fetchColumn() === false) {
        throw new ApiError(404, 'NOT_FOUND', 'ファイルが見つかりません。');
    }
}

function listShares(int $owner, int $fileId): array
{
    $db = db();
    assertOwnedFile($db, $owner, $fileId);
    $rows = query($db, 'SELECT * FROM shares WHERE file_id = ? AND created_by = ? ORDER BY id DESC',
        [$fileId, $owner])->fetchAll();
    return array_map('sharePayload', $rows);
}

function createShare(int $owner, int $fileId, array $body): array
{
    $days = $body['expires_in_days'] ?? null;
    $limit = $body['download_limit'] ?? null;
    $password = $body['password'] ?? null;
    if (!in_array($days, [1, 3, 7, 14, 30], true) || !array_key_exists('download_limit', $body)
        || !in_array($limit, [null, 1, 3, 5], true)
        || ($password !== null && (!is_string($password) || str_contains($password, "\0")
            || utf8Length($password) < 8 || utf8Length($password) > 128))) {
        badInput();
    }
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $expiration = (new DateTimeImmutable())->modify("+$days days")->format('Y-m-d H:i:s.u');
    $db = db();
    $passwordHash = $password === null ? null : passwordDigest($password);
    $share = transaction($db, static function () use ($db, $owner, $fileId, $token, $passwordHash, $expiration, $limit): array {
        assertOwnedFile($db, $owner, $fileId, true);
        query($db, 'INSERT INTO shares (file_id, created_by, token_hash, password_hash, expires_at, download_limit, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))',
            [$fileId, $owner, hash('sha256', $token, true), $passwordHash, $expiration, $limit]);
        return query($db, 'SELECT * FROM shares WHERE id = ?', [(int) $db->lastInsertId()])->fetch();
    });
    return [...sharePayload($share), 'token' => $token, 'share_url' => env('APP_URL') . '/#/s/' . $token];
}

function revokeShare(int $owner, int $shareId): array
{
    $db = db();
    return transaction($db, static function () use ($db, $owner, $shareId): array {
        $share = query($db, 'SELECT s.* FROM shares s JOIN files f ON f.id = s.file_id
            WHERE s.id = ? AND s.created_by = ? AND f.owner_id = ? FOR UPDATE OF s', [$shareId, $owner, $owner])->fetch();
        if ($share === false) {
            throw new ApiError(404, 'NOT_FOUND', '共有が見つかりません。');
        }
        if ($share['revoked_at'] === null) {
            query($db, 'UPDATE shares SET revoked_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6) WHERE id = ?', [$shareId]);
            $share = query($db, 'SELECT * FROM shares WHERE id = ?', [$shareId])->fetch();
        }
        return sharePayload($share);
    });
}

function findPublicShare(PDO $db, string $field, string|int $value, bool $lock = false): ?array
{
    $column = $field === 'token' ? 'token_hash' : 'id';
    if ($lock) {
        // Lock the file before the share, in the same order as deletion and its cascade.
        $fileId = query($db, "SELECT file_id FROM shares WHERE $column = ?", [$value])->fetchColumn();
        if ($fileId === false || query($db, 'SELECT id FROM files WHERE id = ? FOR SHARE', [(int) $fileId])->fetchColumn() === false) {
            return null;
        }
    }
    $row = query($db, "SELECT s.*, f.original_name, f.mime_type, f.size_bytes, f.previewable, f.storage_key
        FROM shares s JOIN files f ON f.id = s.file_id WHERE s.$column = ?" . ($lock ? ' FOR UPDATE OF s' : ''),
        [$value])->fetch();
    return $row === false ? null : $row;
}

function accessEvent(PDO $db, ?array $share, string $action, string $reason = 'OK'): void
{
    $userAgent = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);
    if (preg_match('//u', $userAgent) !== 1) {
        $userAgent = '';
    }
    query($db, 'INSERT INTO access_logs (share_id, file_id, file_name_snapshot, action, outcome, reason_code,
        ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))', [
        $share['id'] ?? null, $share['file_id'] ?? null, $share['original_name'] ?? null, $action,
        $reason === 'OK' ? 'success' : 'failure', $reason, ipBytes(), $userAgent ?: null,
    ]);
}

function publicUnavailable(int $status = 410): ApiError
{
    return new ApiError($status, 'PUBLIC_UNAVAILABLE', 'この共有リンクは利用できません。送信者にリンクの再発行をご依頼ください。');
}

function isPublicPreviewable(array $share): bool
{
    return (bool) $share['previewable'] && in_array($share['mime_type'], [
        'image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'text/plain',
    ], true);
}

function publicMetadata(array $share, bool $unlocked): array
{
    $settings = sharePayload($share);
    header('X-Share-Context: ' . $_SESSION['grant_tag']);
    return [
        'file_name' => $share['original_name'],
        'size_bytes' => (int) $share['size_bytes'],
        'mime_type' => $share['mime_type'],
        'previewable' => isPublicPreviewable($share),
        'password_required' => $settings['password_required'],
        'unlocked' => $unlocked,
        'expires_at' => $settings['expires_at'],
        'download_limit' => $settings['download_limit'],
        'download_count' => $settings['download_count'],
    ];
}

function resolveShare(array $body): array
{
    $token = $body['token'] ?? null;
    unset($_SESSION['share_id'], $_SESSION['unlocked'], $_SESSION['last_used'], $_SESSION['grant_tag']);
    $db = db();
    $share = transaction($db, static function () use ($db, $token): array|ApiError {
        $share = is_string($token) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token)
            ? findPublicShare($db, 'token', hash('sha256', $token, true), true) : null;
        $reason = $share === null ? 'NOT_FOUND' : shareReason($share);
        accessEvent($db, $share, 'resolve', $reason ?? 'OK');
        return $reason === null ? $share : publicUnavailable($share === null ? 404 : 410);
    });
    if ($share instanceof ApiError) {
        throw $share;
    }
    $unlocked = $share['password_hash'] === null;
    rotateSession([
        'share_id' => (int) $share['id'], 'unlocked' => $unlocked, 'last_used' => time(),
        'grant_tag' => bin2hex(random_bytes(16)),
    ]);
    return publicMetadata($share, $unlocked);
}

function hasPublicContext(): bool
{
    return isset($_SESSION['share_id']) && time() - $_SESSION['last_used'] < IDLE_LIMIT
        && (!isset($_SERVER['HTTP_X_SHARE_CONTEXT']) || hash_equals($_SESSION['grant_tag'], $_SERVER['HTTP_X_SHARE_CONTEXT']));
}

function currentShare(): array
{
    if (!hasPublicContext()) {
        unauthorized();
    }
    $share = findPublicShare(db(), 'id', $_SESSION['share_id']);
    if ($share === null || shareReason($share) !== null) {
        throw publicUnavailable();
    }
    $_SESSION['last_used'] = time();
    return publicMetadata($share, $_SESSION['unlocked']);
}

function unlockShare(array $body): array
{
    $db = db();
    if (!hasPublicContext()) {
        accessEvent($db, null, 'unlock', 'NO_GRANT');
        unauthorized();
    }
    $password = $body['password'] ?? null;
    $result = transaction($db, static function () use ($db, $password): array|ApiError {
        $share = findPublicShare($db, 'id', $_SESSION['share_id'], true);
        $reason = $share === null ? 'NOT_FOUND' : shareReason($share);
        if ($reason !== null) {
            accessEvent($db, $share, 'unlock', $reason);
            return publicUnavailable();
        }
        $failures = query($db, "SELECT created_at FROM access_logs WHERE share_id = ? AND ip_address = ?
            AND action = 'unlock' AND reason_code = 'INVALID_PASSWORD'
            AND created_at > UTC_TIMESTAMP(6) - INTERVAL 30 MINUTE ORDER BY id DESC LIMIT 5",
            [(int) $share['id'], ipBytes()])->fetchAll(PDO::FETCH_COLUMN);
        if (attemptWindowBlocked($failures)) {
            accessEvent($db, $share, 'unlock', 'RATE_LIMITED');
            return new ApiError(429, 'RATE_LIMITED', '試行回数の上限に達しました。時間をおいて再度お試しください。');
        }
        if ($share['password_hash'] !== null && (!is_string($password) || $password === ''
            || strlen($password) > 1024 || str_contains($password, "\0") || !checkPassword($password, $share['password_hash']))) {
            accessEvent($db, $share, 'unlock', 'INVALID_PASSWORD');
            return new ApiError(401, 'INVALID_PASSWORD', '共有パスワードを確認してください。');
        }
        accessEvent($db, $share, 'unlock');
        return $share;
    });
    if ($result instanceof ApiError) {
        throw $result;
    }
    $_SESSION['unlocked'] = true;
    $_SESSION['last_used'] = time();
    return publicMetadata($result, true);
}

function streamSharedFile(string $action): void
{
    $db = db();
    if (!hasPublicContext()) {
        accessEvent($db, null, $action, 'NO_GRANT');
        unauthorized();
    }
    $preview = $action === 'preview';
    $stream = null;
    try {
        $result = transaction($db, static function () use ($db, $action, $preview, &$stream): array|ApiError {
            $share = findPublicShare($db, 'id', $_SESSION['share_id'], true);
            $reason = $share === null ? 'NOT_FOUND' : shareReason($share);
            if ($reason !== null) {
                accessEvent($db, $share, $action, $reason);
                return publicUnavailable();
            }
            if (!$_SESSION['unlocked']) {
                accessEvent($db, $share, $action, 'PASSWORD_REQUIRED');
                return new ApiError(401, 'PASSWORD_REQUIRED', '共有パスワードが必要です。');
            }
            if ($preview && !isPublicPreviewable($share)) {
                accessEvent($db, $share, $action, 'PREVIEW_UNSUPPORTED');
                return new ApiError(415, 'PREVIEW_UNSUPPORTED', 'このファイルはプレビュー非対応です。');
            }
            try {
                $location = privateDirectory(env('STORAGE_PATH')) . DIRECTORY_SEPARATOR . $share['storage_key'];
                $stream = @fopen($location, 'rb');
            } catch (RuntimeException) {
                $stream = false;
            }
            $stat = $stream === false ? false : fstat($stream);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] !== (int) $share['size_bytes']) {
                accessEvent($db, $share, $action, 'STORAGE_ERROR');
                return new ApiError(500, 'STORAGE_ERROR', 'ファイルを読み込めませんでした。');
            }
            if (!$preview && $share['download_limit'] !== null) {
                query($db, 'UPDATE shares SET download_count = download_count + 1, updated_at = UTC_TIMESTAMP(6) WHERE id = ?',
                    [(int) $share['id']]);
            }
            accessEvent($db, $share, $action);
            return $share;
        });
        if ($result instanceof ApiError) {
            throw $result;
        }
        $_SESSION['last_used'] = time();
        session_write_close();
        $name = rawurlencode($result['original_name']);
        $mime = $result['mime_type'];
        $disposition = $preview ? 'inline' : 'attachment';
        header('Cache-Control: private, no-store');
        header('Content-Type: ' . ($preview && $mime === 'text/plain' ? 'text/plain; charset=UTF-8' : $mime));
        header('Content-Length: ' . $result['size_bytes']);
        header("Content-Disposition: $disposition; filename=\"download\"; filename*=UTF-8''" . $name);
        fpassthru($stream);
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }
}

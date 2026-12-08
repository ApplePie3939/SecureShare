<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/files.php';
require __DIR__ . '/../src/shares.php';
require __DIR__ . '/../src/logs.php';

$requestId = bin2hex(random_bytes(12));
header('X-Request-ID: ' . $requestId);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");

try {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($path === '/api/v1/health' && $method === 'GET') {
        privateDirectory(env('STORAGE_PATH'));
        secret('APP_ENCRYPTION_KEY');
        secret('APP_HMAC_KEY');
        db()->query('SELECT version FROM schema_migrations LIMIT 1')->closeCursor();
        jsonData(['status' => 'ok']);
        return;
    }
    $id = null;
    if (is_string($path) && preg_match('~\A(/api/v1/(?:files|shares))/([1-9][0-9]*)(/shares|/revoke)?\z~', $path, $match)) {
        $id = filter_var($match[2], FILTER_VALIDATE_INT) ?: null;
        if ($id !== null) {
            $path = $match[1] . '/:id' . ($match[3] ?? '');
        }
    }
    $route = "$method $path";
    $actions = [
        'GET /api/v1/csrf' => static fn () => jsonData(['token' => csrfToken()]),
        'POST /api/v1/auth/login' => static fn () => jsonData(login(jsonBody())),
        'POST /api/v1/auth/mfa/totp' => static fn () => jsonData(verifyMfa(jsonBody())),
        'POST /api/v1/auth/mfa/recovery' => static fn () => jsonData(verifyMfa(jsonBody(), recovery: true)),
        'POST /api/v1/auth/recovery-codes' => static fn () => jsonData(regenerateRecoveryCodes(jsonBody())),
        'POST /api/v1/auth/logout' => static function (): void {
            rotateSession([]);
            http_response_code(204);
        },
        'GET /api/v1/auth/me' => static fn () => jsonData(currentAdmin()),
        'GET /api/v1/files' => static fn () => fileList((int) adminUser()['id']),
        'POST /api/v1/files' => static fn () => jsonData(uploadedFile((int) adminUser()['id']), 201),
        'GET /api/v1/files/usage' => static function (): void {
            $used = storageUsed(db(), (int) adminUser()['id']);
            jsonData(['used_bytes' => $used, 'limit_bytes' => STORAGE_LIMIT, 'remaining_bytes' => STORAGE_LIMIT - $used]);
        },
        'DELETE /api/v1/files/:id' => static function () use ($id): void {
            deleteFile((int) adminUser()['id'], $id);
            http_response_code(204);
        },
        'GET /api/v1/files/:id/shares' => static fn () => jsonData(listShares((int) adminUser()['id'], $id)),
        'POST /api/v1/files/:id/shares' => static fn () => jsonData(createShare((int) adminUser()['id'], $id, jsonBody()), 201),
        'POST /api/v1/shares/:id/revoke' => static fn () => jsonData(revokeShare((int) adminUser()['id'], $id)),
        'GET /api/v1/logs' => static function (): void {
            adminUser();
            accessLogList();
        },
        'GET /api/v1/public/csrf' => static fn () => jsonData(['token' => csrfToken()]),
        'POST /api/v1/public/shares/resolve' => static fn () => jsonData(resolveShare(jsonBody())),
        'POST /api/v1/public/shares/unlock' => static fn () => jsonData(unlockShare(jsonBody())),
        'GET /api/v1/public/shares/current' => static fn () => jsonData(currentShare()),
        'GET /api/v1/public/shares/preview' => static fn () => streamSharedFile('preview'),
        'GET /api/v1/public/shares/download' => static fn () => streamSharedFile('download'),
    ];
    if (!isset($actions[$route]) || ($id === null && str_contains($route, '/:id'))) {
        throw new ApiError(404, 'NOT_FOUND', 'ページが見つかりません。');
    }
    startSession(str_starts_with($path, '/api/v1/public/') ? 'public' : 'admin');
    if ($method === 'POST' || $method === 'DELETE') {
        checkCsrf();
    }
    $actions[$route]();
} catch (Throwable $error) {
    if (!$error instanceof ApiError) {
        error_log(json_encode(['request_id' => $requestId, 'status' => 500, 'exception' => $error::class,
            'source' => basename($error->getFile()), 'line' => $error->getLine()]));
        $error = new ApiError(500, 'INTERNAL_ERROR', '処理中にエラーが発生しました。');
    }
    if (!headers_sent()) {
        http_response_code($error->status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage(),
            'request_id' => $requestId]], JSON_UNESCAPED_UNICODE);
    }
}

<?php

declare(strict_types=1);

function adminUser(bool $required = true): ?array
{
    if (($_SESSION['state'] ?? null) === 'authenticated' && time() - $_SESSION['last_used'] < IDLE_LIMIT) {
        $user = query(db(), "SELECT id, email, email_normalized, role FROM users
            WHERE id = ? AND role = 'admin' AND status = 'active'",
            [$_SESSION['user_id']])->fetch();
        if ($user !== false) {
            $_SESSION['last_used'] = time();
            return $user;
        }
    }
    if (($_SESSION['state'] ?? null) === 'authenticated') {
        rotateSession([]);
    }
    if ($required) {
        unauthorized();
    }
    return null;
}

function unauthorized(): never
{
    throw new ApiError(401, 'UNAUTHORIZED', '認証を確認してください。');
}

function rateLimited(): never
{
    throw new ApiError(429, 'RATE_LIMITED', '試行回数の上限に達しました。時間をおいて再度お試しください。');
}

function totpCode(string $secret, int $step): string
{
    $digest = hash_hmac('sha1', pack('J', $step), $secret, true);
    $offset = ord($digest[19]) & 15;
    $number = unpack('N', substr($digest, $offset, 4))[1] & 0x7fffffff;
    return sprintf('%06d', $number % 1000000);
}

function base32(string $value): string
{
    $bits = '';
    foreach (str_split($value) as $byte) {
        $bits .= sprintf('%08b', ord($byte));
    }
    $result = '';
    foreach (str_split($bits, 5) as $chunk) {
        $result .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec(str_pad($chunk, 5, '0'))];
    }
    return $result;
}

function authAttempt(string $email, string $stage, callable $verify): mixed
{
    $db = db();
    $fingerprint = hash_hmac('sha256', $email, secret('APP_HMAC_KEY'), true);
    $ip = ipBytes();
    $lockNames = [
        hash('sha256', "secureshare:$stage:email:" . $fingerprint),
        hash('sha256', "secureshare:$stage:ip:" . $ip),
    ];
    sort($lockNames, SORT_STRING);
    $locks = [];
    try {
        foreach ($lockNames as $name) {
            if ((int) query($db, 'SELECT GET_LOCK(?, 5)', [$name])->fetchColumn() !== 1) {
                throw new ApiError(503, 'BUSY', '時間をおいて再度お試しください。');
            }
            $locks[] = $name;
        }
        $record = static function (string $outcome) use ($db, $fingerprint, $ip, $stage): void {
            query($db, 'INSERT INTO auth_attempts (email_fingerprint, ip_address, stage, outcome, attempted_at)
                VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6))', [$fingerprint, $ip, $stage, $outcome]);
        };
        foreach (['email_fingerprint' => $fingerprint, 'ip_address' => $ip] as $column => $value) {
            $failures = query($db, "SELECT attempted_at FROM auth_attempts WHERE $column = ? AND stage = ?
                AND outcome = 'failure' AND attempted_at > UTC_TIMESTAMP(6) - INTERVAL 30 MINUTE
                AND id > COALESCE((SELECT MAX(id) FROM auth_attempts
                    WHERE $column = ? AND stage = ? AND outcome = 'success'), 0)
                ORDER BY id DESC LIMIT 5", [$value, $stage, $value, $stage])->fetchAll(PDO::FETCH_COLUMN);
            if (attemptWindowBlocked($failures)) {
                $record('blocked');
                rateLimited();
            }
        }
        return transaction($db, static function () use ($db, $verify, $record): mixed {
            $result = $verify($db);
            $record($result === null ? 'failure' : 'success');
            return $result;
        });
    } finally {
        foreach (array_reverse($locks) as $name) {
            query($db, 'SELECT RELEASE_LOCK(?)', [$name])->closeCursor();
        }
    }
}

function validPasswordInput(mixed $password): bool
{
    return is_string($password) && $password !== '' && strlen($password) <= 1024 && !str_contains($password, "\0");
}

function login(array $body): array
{
    $email = $body['email'] ?? null;
    $password = $body['password'] ?? null;
    if (!is_string($email) || strlen($email) > 254 || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)
        || !validPasswordInput($password)) {
        badInput();
    }
    $email = strtolower(trim($email));
    $user = authAttempt($email, 'password', static function (PDO $db) use ($email, $password): ?array {
        $user = query($db, "SELECT id, password_hash FROM users
            WHERE email_normalized = ? AND role = 'admin' AND status = 'active'", [$email])->fetch();
        $dummy = '$argon2id$v=19$m=65536,t=4,p=1$bEhQQUNZY1hTNHBEYkViSg$XRMzx5NbNZntm6bPZPhrj7s+qx0M2RAESZlIhVHwaMk';
        $valid = checkPassword($password, $user['password_hash'] ?? $dummy);
        return $user !== false && $valid ? $user : null;
    });
    if ($user === null) {
        unauthorized();
    }
    rotateSession(['state' => 'mfa_pending', 'user_id' => (int) $user['id'], 'email' => $email, 'pending_until' => time() + 300]);
    return ['state' => 'mfa_pending'];
}

function requirePendingMfa(): void
{
    if (($_SESSION['state'] ?? null) !== 'mfa_pending' || $_SESSION['pending_until'] <= time()) {
        if (($_SESSION['state'] ?? null) === 'mfa_pending') {
            rotateSession([]);
        }
        throw new ApiError(401, 'MFA_SESSION_EXPIRED', '認証の有効期限が切れました。再度ログインしてください。');
    }
}

function totpInput(mixed $code): string
{
    if (!is_string($code) || !preg_match('/\A[0-9]{6}\z/', $code)) {
        badInput();
    }
    return $code;
}

function recoveryCodeInput(mixed $code): string
{
    if (!is_string($code) || strlen($code) > 32) {
        badInput();
    }
    $normalized = strtoupper(preg_replace('/[[:space:]-]/', '', $code));
    if (!preg_match('/\A[A-Z2-7]{26}\z/', $normalized)) {
        badInput();
    }
    return $normalized;
}

function lockActiveAdmin(PDO $db, int $userId): array|false
{
    return query($db, "SELECT password_hash FROM users WHERE id = ? AND role = 'admin' AND status = 'active' FOR UPDATE",
        [$userId])->fetch();
}

function lockMfa(PDO $db, int $userId): array|false
{
    return query($db, 'SELECT secret_ciphertext, last_accepted_step FROM user_mfa WHERE user_id = ? FOR UPDATE',
        [$userId])->fetch();
}

function acceptTotp(PDO $db, int $userId, array $mfa, string $code): bool
{
    $encrypted = $mfa['secret_ciphertext'];
    $nonceLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    $key = sodium_crypto_secretbox_open(substr($encrypted, $nonceLength),
        substr($encrypted, 0, $nonceLength), secret('APP_ENCRYPTION_KEY'));
    if ($key === false) {
        throw new RuntimeException('Cannot decrypt MFA configuration');
    }
    $current = intdiv(time(), 30);
    foreach ([$current, $current - 1, $current + 1] as $step) {
        if ($step > (int) $mfa['last_accepted_step'] && hash_equals(totpCode($key, $step), $code)) {
            query($db, 'UPDATE user_mfa SET last_accepted_step = ?, updated_at = UTC_TIMESTAMP(6) WHERE user_id = ?',
                [$step, $userId]);
            return true;
        }
    }
    return false;
}

function consumeRecoveryCode(PDO $db, int $userId, string $code): bool
{
    $id = query($db, 'SELECT id FROM mfa_recovery_codes WHERE user_id = ? AND code_hash = ? AND used_at IS NULL FOR UPDATE',
        [$userId, hash('sha256', $code, true)])->fetchColumn();
    if ($id === false) {
        return false;
    }
    query($db, 'UPDATE mfa_recovery_codes SET used_at = UTC_TIMESTAMP(6) WHERE id = ?', [$id]);
    return true;
}

function verifyMfa(array $body, bool $recovery = false): array
{
    requirePendingMfa();
    $input = $body['code'] ?? null;
    $code = $recovery ? recoveryCodeInput($input) : totpInput($input);
    $userId = $_SESSION['user_id'];
    $valid = authAttempt($_SESSION['email'], 'totp', static function (PDO $db) use ($code, $userId, $recovery): ?bool {
        $user = lockActiveAdmin($db, $userId);
        $mfa = lockMfa($db, $userId);
        requirePendingMfa();
        if ($user === false || $mfa === false) {
            return null;
        }
        $accepted = $recovery ? consumeRecoveryCode($db, $userId, $code) : acceptTotp($db, $userId, $mfa, $code);
        if (!$accepted) {
            return null;
        }
        query($db, 'UPDATE users SET last_login_at = UTC_TIMESTAMP(6) WHERE id = ?', [$userId]);
        return true;
    });
    if ($valid === null) {
        unauthorized();
    }
    rotateSession(['state' => 'authenticated', 'user_id' => $userId, 'last_used' => time()]);
    return ['state' => 'authenticated'];
}

function regenerateRecoveryCodes(array $body): array
{
    $user = adminUser();
    $userId = (int) $user['id'];
    $password = $body['password'] ?? null;
    if (!validPasswordInput($password)) {
        badInput();
    }
    $code = totpInput($body['totp_code'] ?? null);
    $codes = authAttempt($user['email_normalized'], 'totp', static function (PDO $db) use ($userId, $password, $code): ?array {
        $user = lockActiveAdmin($db, $userId);
        if ($user === false) {
            unauthorized();
        }
        $mfa = lockMfa($db, $userId);
        if ($mfa === false || !checkPassword($password, $user['password_hash']) || !acceptTotp($db, $userId, $mfa, $code)) {
            return null;
        }
        query($db, 'DELETE FROM mfa_recovery_codes WHERE user_id = ?', [$userId]);
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $newCode = base32(random_bytes(16));
            query($db, 'INSERT INTO mfa_recovery_codes (user_id, code_hash, created_at) VALUES (?, ?, UTC_TIMESTAMP(6))',
                [$userId, hash('sha256', $newCode, true)]);
            $codes[] = implode('-', str_split($newCode, 6));
        }
        return $codes;
    });
    if ($codes === null) {
        throw new ApiError(401, 'REAUTH_FAILED', 'パスワードと認証アプリの新しいコードを確認してください。');
    }
    return ['codes' => $codes];
}

function currentAdmin(): array
{
    $user = adminUser();
    $userId = (int) $user['id'];
    $remaining = query(db(), 'SELECT COUNT(*) FROM mfa_recovery_codes WHERE user_id = ? AND used_at IS NULL',
        [$userId])->fetchColumn();
    return ['id' => $userId, 'email' => $user['email'], 'role' => $user['role'], 'recovery_codes_remaining' => (int) $remaining];
}

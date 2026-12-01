<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/auth.php';

$email = trim($argv[1] ?? '');
if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php bin/create-admin.php admin@example.test\n");
    exit(1);
}

fwrite(STDOUT, 'Password (12 characters minimum, input hidden): ');
if (function_exists('stream_isatty') && stream_isatty(STDIN)) {
    $terminal = trim((string) shell_exec('stty -g'));
    if ($terminal === '') {
        fwrite(STDERR, "Cannot disable terminal echo.\n");
        exit(1);
    }
    shell_exec('stty -echo');
    try {
        $password = rtrim((string) fgets(STDIN), "\r\n");
    } finally {
        shell_exec('stty ' . escapeshellarg($terminal));
        fwrite(STDOUT, "\n");
    }
} else {
    $password = rtrim((string) fgets(STDIN), "\r\n");
}
if (strlen($password) > 1024 || utf8Length($password) < 12 || str_contains($password, "\0")) {
    fwrite(STDERR, "Invalid password length or content.\n");
    exit(1);
}

$key = random_bytes(32);
$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
$encrypted = $nonce . sodium_crypto_secretbox($key, $nonce, secret('APP_ENCRYPTION_KEY'));
$digest = passwordDigest($password);
$db = db();
transaction($db, static function () use ($db, $email, $digest, $encrypted): void {
    query($db, 'INSERT INTO users (email, email_normalized, password_hash, created_at, updated_at)
        VALUES (?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$email, strtolower($email), $digest]);
    query($db, 'INSERT INTO user_mfa (user_id, secret_ciphertext, enabled_at, created_at, updated_at)
        VALUES (?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [(int) $db->lastInsertId(), $encrypted]);
});
echo 'TOTP setup key (base32): ' . base32($key) . PHP_EOL;
echo "Authenticator settings: SecureShare, SHA-1, 6 digits, 30 seconds.\n";

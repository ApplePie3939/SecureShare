<?php

declare(strict_types=1);

date_default_timezone_set('UTC');

const FILE_LIMIT = 20 * 1024 * 1024;
const STORAGE_LIMIT = 1024 * 1024 * 1024;
const IDLE_LIMIT = 1800;

final class ApiError extends RuntimeException
{
    public function __construct(public int $status, public string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

function env(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException("Missing configuration: $name");
    }
    return $value;
}

function secret(string $name): string
{
    $value = base64_decode(env($name), true);
    if ($value === false || strlen($value) !== 32) {
        throw new RuntimeException("Invalid secret configuration: $name");
    }
    return $value;
}

function db(): PDO
{
    static $db;
    return $db ??= new PDO(
        'mysql:host=' . env('DB_HOST') . ';dbname=' . env('DB_DATABASE') . ';charset=utf8mb4',
        env('DB_USERNAME'),
        env('DB_PASSWORD'),
        [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'"],
    );
}

function query(PDO $db, string $sql, array $parameters = []): PDOStatement
{
    $statement = $db->prepare($sql);
    foreach (array_values($parameters) as $index => $value) {
        $type = match (true) {
            is_int($value) => PDO::PARAM_INT,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
        $statement->bindValue($index + 1, $value, $type);
    }
    $statement->execute();
    return $statement;
}

function transaction(PDO $db, callable $operation): mixed
{
    $db->beginTransaction();
    try {
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function jsonData(mixed $data, int $status = 200, ?array $meta = null): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    $result = ['data' => $data];
    if ($meta !== null) {
        $result['meta'] = $meta;
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

function badInput(): never
{
    throw new ApiError(422, 'VALIDATION_FAILED', '入力内容を確認してください。');
}

function jsonBody(): array
{
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        badInput();
    }
    $body = file_get_contents('php://input', false, null, 0, 8193);
    if ($body === false || strlen($body) > 8192) {
        badInput();
    }
    try {
        $decoded = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        badInput();
    }
    if (!$decoded instanceof stdClass) {
        badInput();
    }
    return (array) $decoded;
}

function startSession(string $scope): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) IDLE_LIMIT);
    session_save_path(privateDirectory(env('SESSION_PATH') . DIRECTORY_SEPARATOR . $scope));
    session_name($scope === 'admin' ? 'SECURESHARE_ADMIN' : 'SECURESHARE_PUBLIC');
    session_set_cookie_params([
        'path' => '/api/v1',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if (!session_start()) {
        throw new RuntimeException('Session start failed');
    }
}

function privateDirectory(string $directory): string
{
    $resolved = realpath($directory);
    $root = realpath(__DIR__ . '/../public');
    if ($resolved === false || $root === false || !is_dir($resolved) || !is_writable($resolved)
        || str_starts_with(strtolower($resolved . DIRECTORY_SEPARATOR), strtolower($root . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('Invalid private directory');
    }
    return $resolved;
}

function csrfToken(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function checkCsrf(): void
{
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== env('APP_URL')
        || !hash_equals(csrfToken(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        throw new ApiError(403, 'FORBIDDEN', 'ページを再読み込みして、もう一度お試しください。');
    }
}

function rotateSession(array $state): void
{
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Session rotation failed');
    }
    $_SESSION = $state;
}

function ipBytes(): string
{
    $ip = inet_pton($_SERVER['REMOTE_ADDR'] ?? '::') ?: str_repeat("\0", 16);
    return strlen($ip) === 4 ? str_repeat("\0", 10) . "\xff\xff" . $ip : $ip;
}

function utcIso(string $value): string
{
    return (new DateTimeImmutable($value))->format('Y-m-d\TH:i:s\Z');
}

function attemptWindowBlocked(array $failures): bool
{
    if (count($failures) < 5) {
        return false;
    }
    $latest = new DateTimeImmutable($failures[0]);
    $oldest = new DateTimeImmutable($failures[4]);
    return $latest > (new DateTimeImmutable())->modify('-15 minutes') && $latest < $oldest->modify('+15 minutes');
}

function passwordDigest(string $password): string
{
    // Pre-hash only when bcrypt is the available fallback, so long inputs are never truncated.
    if (defined('PASSWORD_ARGON2ID')) {
        return password_hash($password, PASSWORD_ARGON2ID);
    }
    return 'sha256:' . password_hash(hash('sha256', $password), PASSWORD_DEFAULT);
}

function checkPassword(string $password, string $digest): bool
{
    if (str_starts_with($digest, 'sha256:')) {
        return password_verify(hash('sha256', $password), substr($digest, 7));
    }
    return password_verify($password, $digest);
}

function utf8Length(string $value): int
{
    $length = preg_match_all('/./us', $value);
    if ($length === false) {
        badInput();
    }
    return $length;
}

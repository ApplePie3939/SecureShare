<?php

declare(strict_types=1);

function accessLogBoundary(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    if (!is_string($value) || !preg_match(
        '/\A\d{4}-\d{2}-\d{2}[Tt](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:[Zz]|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/',
        $value
    )) {
        badInput();
    }
    try {
        $date = new DateTimeImmutable($value);
    } catch (Exception) {
        badInput();
    }
    $errors = DateTimeImmutable::getLastErrors();
    if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
        badInput();
    }
    $utc = $date->setTimezone(new DateTimeZone('UTC'));
    $year = (int) $utc->format('Y');
    if ($year < 1000 || $year > 9999) {
        badInput();
    }
    return $utc->format('Y-m-d H:i:s.u');
}

function accessLogPayload(array $row): array
{
    $ip = $row['ip_address'];
    if (strlen($ip) === 16 && str_starts_with($ip, str_repeat("\0", 10) . "\xff\xff")) {
        $ip = substr($ip, 12);
    }
    $address = in_array(strlen($ip), [4, 16], true) ? inet_ntop($ip) : false;
    return [
        'id' => (int) $row['id'],
        'file_name' => $row['file_name_snapshot'],
        'action' => $row['action'],
        'outcome' => $row['outcome'],
        'reason_code' => $row['reason_code'],
        'ip_address' => $address === false ? '' : $address,
        'created_at' => (new DateTimeImmutable($row['created_at']))->format('Y-m-d\TH:i:s.u\Z'),
    ];
}

function accessLogList(): void
{
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 100)]]);
    $perPage = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $action = $_GET['action'] ?? null;
    $outcome = $_GET['outcome'] ?? null;
    $from = accessLogBoundary($_GET['from'] ?? null);
    $to = accessLogBoundary($_GET['to'] ?? null);
    if ($page === false || $perPage === false
        || ($action !== null && !in_array($action, ['resolve', 'unlock', 'preview', 'download'], true))
        || ($outcome !== null && !in_array($outcome, ['success', 'failure'], true))
        || ($from !== null && $to !== null && $from >= $to)) {
        badInput();
    }

    $conditions = ['1 = 1'];
    $parameters = [];
    foreach ([
        'action = ?' => $action,
        'outcome = ?' => $outcome,
        'created_at >= ?' => $from,
        'created_at < ?' => $to,
    ] as $condition => $value) {
        if ($value !== null) {
            $conditions[] = $condition;
            $parameters[] = $value;
        }
    }
    $filter = implode(' AND ', $conditions);
    $db = db();
    [$total, $rows] = transaction($db, static function () use ($db, $filter, $parameters, $page, $perPage): array {
        $total = (int) query($db, "SELECT COUNT(*) FROM access_logs WHERE $filter", $parameters)->fetchColumn();
        $rows = query($db, "SELECT id, file_name_snapshot, action, outcome, reason_code, ip_address, created_at
            FROM access_logs WHERE $filter ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
            [...$parameters, $perPage, ($page - 1) * $perPage])->fetchAll();
        return [$total, $rows];
    });

    jsonData(array_map('accessLogPayload', $rows), 200, [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage),
    ]);
}

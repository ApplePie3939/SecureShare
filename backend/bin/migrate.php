<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$db = db();
$db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(64) PRIMARY KEY, applied_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
foreach (glob(__DIR__ . '/../database/migrations/*.sql') as $path) {
    $version = basename($path, '.sql');
    if (query($db, 'SELECT 1 FROM schema_migrations WHERE version = ?', [$version])->fetchColumn() !== false) {
        continue;
    }
    foreach (explode(';', file_get_contents($path)) as $statement) {
        if (trim($statement) !== '') {
            $db->exec($statement);
        }
    }
    query($db, 'INSERT INTO schema_migrations VALUES (?, UTC_TIMESTAMP(6))', [$version]);
    echo "Applied $version\n";
}

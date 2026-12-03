<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/files.php';

if (($argv[1] ?? '') !== 'clean-trash' || $argc > 3
    || !preg_match('/\A--older-than=(\d{1,4})h\z/', $argv[2] ?? '--older-than=24h', $match)) {
    fwrite(STDERR, "Usage: php bin/storage.php clean-trash [--older-than=24h]\n");
    exit(1);
}

[, $trash] = storageAndTrashDirectories();
$cutoff = time() - (int) $match[1] * 3600;
$db = db();
$removed = 0;
$failed = 0;
foreach (new FilesystemIterator($trash) as $entry) {
    $key = $entry->getFilename();
    if (!preg_match('/\A[a-f0-9]{64}\z/', $key) || $entry->isLink() || !$entry->isFile() || $entry->getCTime() > $cutoff) {
        continue;
    }
    if (query($db, 'SELECT 1 FROM files WHERE storage_key = ?', [$key])->fetchColumn() !== false) {
        continue;
    }
    if (@unlink($entry->getPathname())) {
        $removed++;
    } else {
        $failed++;
    }
}
echo "Removed: $removed. Failed: $failed.\n";
exit($failed === 0 ? 0 : 1);

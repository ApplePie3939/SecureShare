<?php

declare(strict_types=1);

function filePayload(array $file): array
{
    return [
        'id' => (int) $file['id'],
        'name' => $file['original_name'],
        'extension' => $file['extension'],
        'mime_type' => $file['mime_type'],
        'size_bytes' => (int) $file['size_bytes'],
        'previewable' => (bool) $file['previewable'],
        'active_share_count' => (int) $file['active_share_count'],
        'created_at' => utcIso($file['created_at']),
    ];
}

function fileList(int $owner): void
{
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 100)]]);
    $perPage = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $name = $_GET['q'] ?? '';
    if ($page === false || $perPage === false || !is_string($name) || utf8Length($name) > 255) {
        badInput();
    }
    $filter = "f.owner_id = ? AND f.original_name LIKE ? ESCAPE '!'";
    $parameters = [$owner, '%' . strtr($name, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'];
    $db = db();
    $total = (int) query($db, "SELECT COUNT(*) FROM files f WHERE $filter", $parameters)->fetchColumn();
    $files = query($db, "SELECT f.*, (SELECT COUNT(*) FROM shares s WHERE s.file_id = f.id
        AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP(6)
        AND (s.download_limit IS NULL OR s.download_count < s.download_limit)) AS active_share_count
        FROM files f WHERE $filter ORDER BY f.created_at DESC, f.id DESC LIMIT ? OFFSET ?",
        [...$parameters, $perPage, ($page - 1) * $perPage])->fetchAll();
    jsonData(array_map('filePayload', $files), 200, [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage),
    ]);
}

function unsupportedFile(): never
{
    throw new ApiError(415, 'UNSUPPORTED_FILE', 'ファイルの形式または内容を確認してください。');
}

function normalizeFilename(string $name): string
{
    $name = Normalizer::normalize($name, Normalizer::FORM_C);
    if ($name === false) {
        badInput();
    }
    $name = preg_replace('~[\p{Cc}\p{Cf}/\\\\]~u', '', $name);
    $name = rtrim(trim($name), '. ');
    if ($name === '' || strlen($name) > 255) {
        badInput();
    }
    return $name;
}

function zipType(string $path, string $extension): string
{
    $stream = fopen($path, 'rb');
    $signature = fread($stream, 4);
    fclose($stream);
    if (!in_array($signature, ["PK\x03\x04", "PK\x05\x06"], true)) {
        unsupportedFile();
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
        unsupportedFile();
    }
    try {
        if ($zip->numFiles > 10000) {
            unsupportedFile();
        }
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if ($entry === false || ($entry['encryption_method'] ?? -1) !== ZipArchive::EM_NONE) {
                unsupportedFile();
            }
            $name = str_replace('\\', '/', $entry['name']);
            if (str_starts_with($name, '/') || preg_match('/\A[a-z]:/i', $name)
                || str_contains($name, "\0") || in_array('..', explode('/', $name), true)) {
                unsupportedFile();
            }
            if ($extension !== 'zip' && str_ends_with(strtolower($name), '/vbaproject.bin')) {
                unsupportedFile();
            }
        }
        if ($extension === 'zip') {
            return 'application/zip';
        }
        [$mainPart, $contentType, $mime] = $extension === 'docx'
            ? ['word/document.xml', 'wordprocessingml.document.main+xml', 'wordprocessingml.document']
            : ['xl/workbook.xml', 'spreadsheetml.sheet.main+xml', 'spreadsheetml.sheet'];
        $manifest = $zip->statName('[Content_Types].xml');
        if ($manifest === false || $manifest['size'] > 1024 * 1024 || $zip->locateName($mainPart) === false) {
            unsupportedFile();
        }
        $xml = $zip->getFromName('[Content_Types].xml', 1024 * 1024);
        $manifestXml = new DOMDocument();
        if ($xml === false || !$manifestXml->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $manifestXml->doctype !== null
            || $manifestXml->documentElement?->localName !== 'Types'
            || $manifestXml->documentElement?->namespaceURI !== 'http://schemas.openxmlformats.org/package/2006/content-types') {
            unsupportedFile();
        }
        $found = false;
        foreach ($manifestXml->documentElement->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $type = $node->getAttribute('ContentType');
            if (stripos($type, 'macroenabled') !== false) {
                unsupportedFile();
            }
            $found = $found || ($node->localName === 'Override' && $node->getAttribute('PartName') === "/$mainPart"
                && $type === "application/vnd.openxmlformats-officedocument.$contentType");
        }
        if (!$found) {
            unsupportedFile();
        }
        return "application/vnd.openxmlformats-officedocument.$mime";
    } finally {
        $zip->close();
    }
}

function detectFile(string $path, string $extension): string
{
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $images = ['jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP];
    if (isset($images[$extension])) {
        $image = @getimagesize($path);
        if ($image !== false && $image[2] === $images[$extension] && $image['mime'] === $mime) {
            return $mime;
        }
    } elseif ($extension === 'pdf' && $mime === 'application/pdf'
        && file_get_contents($path, false, null, 0, 5) === '%PDF-') {
        return $mime;
    } elseif ($extension === 'txt' && $mime === 'text/plain') {
        $text = file_get_contents($path);
        if ($text !== false && !str_contains($text, "\0") && preg_match('//u', $text) === 1) {
            return $mime;
        }
    } elseif (in_array($extension, ['zip', 'docx', 'xlsx'], true)
        && in_array($mime, ['application/zip', 'application/x-empty', 'application/octet-stream',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], true)) {
        return zipType($path, $extension);
    }
    unsupportedFile();
}

function uploadedFile(int $owner): array
{
    $file = $_FILES['file'] ?? [];
    $error = $file['error'] ?? null;
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 21 * 1024 * 1024 || in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new ApiError(413, 'FILE_TOO_LARGE', '1ファイルの上限は20 MiBです。');
    }
    if (count($_FILES) !== 1 || $error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        badInput();
    }
    $path = $file['tmp_name'];
    $size = filesize($path);
    if ($size === false) {
        throw new RuntimeException('Upload size unavailable');
    }
    if ($size > FILE_LIMIT) {
        throw new ApiError(413, 'FILE_TOO_LARGE', '1ファイルの上限は20 MiBです。');
    }
    $name = normalizeFilename($file['name']);
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $mime = detectFile($path, $extension);
    $digest = hash_file('sha256', $path, true);
    if ($digest === false) {
        throw new RuntimeException('Upload checksum unavailable');
    }
    $previewable = !in_array($extension, ['zip', 'docx', 'xlsx'], true);
    $directory = privateDirectory(env('STORAGE_PATH'));
    $key = bin2hex(random_bytes(32));
    $temporary = $directory . DIRECTORY_SEPARATOR . ".upload-$key";
    $target = $directory . DIRECTORY_SEPARATOR . $key;
    $db = db();
    $moved = false;
    try {
        return transaction($db, static function () use ($db, $owner, $size, $path, $temporary, $target,
            $key, $name, $extension, $mime, $digest, $previewable, &$moved): array {
            query($db, 'SELECT id FROM users WHERE id = ? FOR UPDATE', [$owner])->fetchColumn();
            if (storageUsed($db, $owner) + $size > STORAGE_LIMIT) {
                throw new ApiError(413, 'QUOTA_EXCEEDED', '保存容量の上限は1 GiBです。');
            }
            if (!move_uploaded_file($path, $temporary) || !chmod($temporary, 0600) || !rename($temporary, $target)) {
                throw new RuntimeException('Cannot save uploaded file');
            }
            $moved = true;
            query($db, 'INSERT INTO files (owner_id, original_name, storage_key, extension, mime_type, size_bytes,
                sha256, previewable, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))',
                [$owner, $name, $key, $extension, $mime, $size, $digest, (int) $previewable]);
            $file = query($db, 'SELECT *, 0 AS active_share_count FROM files WHERE id = ?', [(int) $db->lastInsertId()])->fetch();
            return filePayload($file);
        });
    } catch (Throwable $error) {
        if (is_file($temporary)) {
            unlink($temporary);
        }
        if ($moved) {
            unlink($target);
        }
        throw $error;
    }
}

function storageUsed(PDO $db, int $owner): int
{
    return (int) query($db, 'SELECT COALESCE(SUM(size_bytes), 0) FROM files WHERE owner_id = ?', [$owner])->fetchColumn();
}

function storageAndTrashDirectories(): array
{
    $storage = privateDirectory(env('STORAGE_PATH'));
    $trashPath = env('TRASH_PATH');
    if (!is_dir($trashPath)) {
        @mkdir($trashPath, 0700);
    }
    $trash = privateDirectory($trashPath);
    $storageDevice = @stat($storage);
    $trashDevice = @stat($trash);
    if ($storage === $trash || $storageDevice === false || $trashDevice === false || $storageDevice['dev'] !== $trashDevice['dev']) {
        throw new RuntimeException('Trash and storage must be distinct directories on the same filesystem');
    }
    return [$storage, $trash];
}

function deleteFile(int $owner, int $fileId): void
{
    $db = db();
    $quarantined = false;
    $committing = false;
    $db->beginTransaction();
    try {
        $key = query($db, 'SELECT storage_key FROM files WHERE id = ? AND owner_id = ? FOR UPDATE',
            [$fileId, $owner])->fetchColumn();
        if ($key === false) {
            throw new ApiError(404, 'NOT_FOUND', 'ファイルが見つかりません。');
        }
        [$storage, $trash] = storageAndTrashDirectories();
        $source = $storage . DIRECTORY_SEPARATOR . $key;
        $destination = $trash . DIRECTORY_SEPARATOR . $key;
        if (!is_file($source) || is_link($source)
            || file_exists($destination) || is_link($destination) || !@rename($source, $destination)) {
            throw new ApiError(409, 'FILE_DELETE_CONFLICT', '保存ファイルを削除できませんでした。');
        }
        $quarantined = true;
        query($db, 'DELETE FROM files WHERE id = ? AND owner_id = ?', [$fileId, $owner]);
        $committing = true;
        $db->commit();
    } catch (Throwable $error) {
        $canRollback = $db->inTransaction();
        try {
            if ($quarantined) {
                if ($committing) {
                    // Keep the isolated file when the database outcome is unknown.
                    error_log(json_encode(['event' => 'file_delete_commit_unknown', 'file_id' => $fileId]));
                } elseif (!@rename($destination, $source)) {
                    error_log(json_encode(['event' => 'file_delete_restore_failed', 'file_id' => $fileId]));
                }
            }
        } finally {
            if ($canRollback) {
                $db->rollBack();
            }
        }
        throw $error;
    }
    if (!@unlink($destination)) {
        error_log(json_encode(['event' => 'file_delete_cleanup_failed', 'file_id' => $fileId]));
    }
}

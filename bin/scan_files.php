<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../config/init.php';
$db = Database::getInstance();
// One worker per database. A crash releases the lock and leaves the job queued.
if ((int)$db->fetchOne("SELECT GET_LOCK('clouddrop:av',0) AS acquired")['acquired'] !== 1) exit;
// Oversized uploads cannot enter INSTREAM. Do not make them wait for the queue.
$db->execute("UPDATE files SET scan_status = 'limited', scan_checked_at = UTC_TIMESTAMP()
    WHERE scan_status = 'pending' AND deleted_at IS NULL AND file_size > ?", [FileScan::MAX_BYTES]);
$deadline = time() + 55;
do {
    // Do not start another disk-heavy scan during an active transfer. Never lock uploads.
    if (FileScan::uploading()) exit;
    $file = $db->fetchOne("SELECT id, filename, file_size, encryption_state, encrypted_dek, scan_status
        FROM files WHERE deleted_at IS NULL AND (scan_status = 'pending'
            OR (scan_status = 'error' AND scan_checked_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE))
        ORDER BY scan_checked_at, id LIMIT 1");
    if (!$file) break;
    try {
        $path = FileStream::resolvePath($file);
        $size = FileStream::plainSize($file, $path);
        if ($size !== (int)$file['file_size']) throw new RuntimeException('Invalid file size');
        $status = FileScan::inspect(FileScan::blocks($file, $path, $size), $size);
    } catch (ScanDeferred) {
        break; // No verdict. Leave the file queued and inaccessible.
    } catch (Throwable $e) {
        $status = 'error';
        error_log('CloudDrop scan failed for file #' . (int)$file['id'] . ' (' . get_class($e) . ')');
    }
    $db->execute("UPDATE files SET scan_status = ?, scan_checked_at = UTC_TIMESTAMP()
        WHERE id = ? AND filename = ? AND deleted_at IS NULL AND scan_status = ?",
        [$status, $file['id'], $file['filename'], $file['scan_status']]);
    echo 'File #' . (int)$file['id'] . ': ' . $status . PHP_EOL;
} while (time() < $deadline);

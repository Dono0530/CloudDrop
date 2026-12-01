<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/config.php';

$ttl = defined('UPLOAD_SESSION_TTL') ? max(3600, (int)UPLOAD_SESSION_TTL) : 86400;
$tempDirectory = realpath(TEMP_DIR);
if ($tempDirectory === false || !is_dir($tempDirectory)) {
    fwrite(STDOUT, "Aucun dossier temporaire à nettoyer.\n");
    exit(0);
}

$now = time();
$cutoff = $now - $ttl;
$removedFiles = 0;
$removedTransfers = 0;
$entries = scandir($tempDirectory);
if (!is_array($entries)) {
    fwrite(STDERR, "Impossible de lire le dossier temporaire.\n");
    exit(1);
}

foreach ($entries as $entry) {
    if (!preg_match('/^(\d{1,10})_([a-f0-9]{32})\.meta$/D', $entry, $matches)) continue;
    $metaPath = $tempDirectory . DIRECTORY_SEPARATOR . $entry;
    if (is_link($metaPath) || !is_file($metaPath)) continue;

    $userId = $matches[1];
    $fileId = $matches[2];
    $lockPath = $tempDirectory . DIRECTORY_SEPARATOR . $userId . '.lock';
    if (is_link($lockPath)) continue;
    $lockHandle = @fopen($lockPath, 'c');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
        if (is_resource($lockHandle)) fclose($lockHandle);
        continue;
    }

    clearstatcache(true, $metaPath);
    if (!is_file($metaPath) || is_link($metaPath) || (int)filemtime($metaPath) > $cutoff) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        continue;
    }

    foreach ($entries as $candidate) {
        if (!preg_match('/^' . preg_quote($userId . '_' . $fileId . '_', '/') . '\d+$/D', $candidate)) continue;
        $chunkPath = $tempDirectory . DIRECTORY_SEPARATOR . $candidate;
        if (is_link($chunkPath) || !is_file($chunkPath)) continue;
        if (@unlink($chunkPath)) $removedFiles++;
    }
    if (@unlink($metaPath)) $removedTransfers++;

    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}

foreach ($entries as $entry) {
    if (!preg_match('/^\d{1,10}_[a-f0-9]{32}\.done$/D', $entry)) continue;
    $donePath = $tempDirectory . DIRECTORY_SEPARATOR . $entry;
    if (is_link($donePath) || !is_file($donePath) || (int)filemtime($donePath) > $cutoff) continue;
    if (@unlink($donePath)) $removedFiles++;
}

fwrite(STDOUT, "Transferts abandonnés supprimés : {$removedTransfers}; fichiers temporaires supprimés : {$removedFiles}.\n");

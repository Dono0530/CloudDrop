<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../includes/UploadStorage.php';

$ttl = defined('UPLOAD_RESUME_TTL') ? (int)UPLOAD_RESUME_TTL : 600;
$tempDirectory = realpath(TEMP_DIR);
if ($tempDirectory === false || !is_dir($tempDirectory)) {
    fwrite(STDOUT, "Aucun dossier temporaire à nettoyer.\n");
    exit(0);
}
$tempDirectory = rtrim($tempDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$cutoff = time() - $ttl;
$removedTransfers = 0;
$removedFiles = 0;
$entries = scandir($tempDirectory);
if (!is_array($entries)) {
    fwrite(STDERR, "Impossible de lire le dossier temporaire.\n");
    exit(1);
}

foreach ($entries as $entry) {
    if (!preg_match('/^(\d{1,10})_([a-f0-9]{32,64})\.meta$/D', $entry, $matches)) continue;
    $userId = (int)$matches[1];
    $fileId = $matches[2];
    $paths = UploadStorage::paths($userId, $fileId);
    $meta = UploadStorage::readJson($paths['meta']);
    if (!is_array($meta)) {
        $modified = @filemtime($paths['meta']);
        if ($modified === false || $modified > $cutoff) continue;
    } elseif (max((int)($meta['updated_at'] ?? 0), (int)@filemtime($paths['meta'])) > $cutoff) {
        continue;
    }
    $lock = UploadStorage::lock($paths['lock'], true);
    if ($lock === false) continue;
    clearstatcache(true, $paths['meta']);
    $meta = UploadStorage::readJson($paths['meta']);
    $modified = @filemtime($paths['meta']);
    if (is_array($meta) && max((int)($meta['updated_at'] ?? 0), (int)$modified) > $cutoff) {
        flock($lock, LOCK_UN);
        fclose($lock);
        continue;
    }
    // Un bloc peut encore être en cours d’écriture pendant une connexion lente.
    $slots = [];
    for ($slot = 0; $slot < UPLOAD_CHUNK_CONCURRENCY; $slot++) {
        $handle = UploadStorage::lock(UploadStorage::transferChunkSlotLockPath($userId, $fileId, $slot), true);
        if ($handle === false) break;
        $slots[] = $handle;
    }
    if (count($slots) < UPLOAD_CHUNK_CONCURRENCY) {
        foreach ($slots as $handle) fclose($handle);
        fclose($lock);
        continue;
    }
    $part = rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part';
    if (is_file($part) && !is_link($part) && @unlink($part)) $removedFiles++;
    $removedFiles += UploadStorage::removeTransferFiles($paths['prefix']);
    if (is_file($paths['meta']) && !is_link($paths['meta']) && @unlink($paths['meta'])) $removedTransfers++;
    foreach ($slots as $handle) fclose($handle);
    flock($lock, LOCK_UN);
    fclose($lock);
}

foreach ($entries as $entry) {
    if (preg_match('/^(\d{1,10})_([a-f0-9]{32,64})\.done$/D', $entry, $matches)) {
        $path = $tempDirectory . $entry;
        if (!is_link($path) && is_file($path) && (int)@filemtime($path) <= $cutoff && @unlink($path)) $removedFiles++;
        continue;
    }
    if (!preg_match('/^(\d{1,10})_([a-f0-9]{32,64})_(.+)$/D', $entry, $matches)) continue;
    $userId = (int)$matches[1];
    $fileId = $matches[2];
    $suffix = $matches[3];
    $metaPath = $tempDirectory . $userId . '_' . $fileId . '.meta';
    $path = $tempDirectory . $entry;
    if ($suffix === 'lock' || str_ends_with($suffix, '.lock')) {
        if (is_file($metaPath) || is_link($path) || !is_file($path) || (int)@filemtime($path) > $cutoff) continue;
        $lock = UploadStorage::lock($path, true);
        if ($lock === false) continue;
        clearstatcache(true, $metaPath);
        if (!is_file($metaPath) && is_file($path) && (int)@filemtime($path) <= $cutoff && @unlink($path)) $removedFiles++;
        flock($lock, LOCK_UN);
        fclose($lock);
        continue;
    }
    if (is_file($metaPath)) continue;
    if (is_link($path) || !is_file($path) || (int)@filemtime($path) > $cutoff) continue;
    $lockPath = UploadStorage::paths($userId, $fileId)['lock'];
    $lock = UploadStorage::lock($lockPath, true);
    if ($lock === false) continue;
    if (!is_file($metaPath) && is_file($path) && !is_link($path) && (int)@filemtime($path) <= $cutoff && @unlink($path)) $removedFiles++;
    flock($lock, LOCK_UN);
    fclose($lock);
}

foreach ($entries as $entry) {
    if (!preg_match('/^\d{1,10}_([a-f0-9]{32,64})\.meta\.[a-f0-9]+\.tmp$/D', $entry)) continue;
    $path = $tempDirectory . $entry;
    if (!is_link($path) && is_file($path) && (int)@filemtime($path) <= $cutoff && @unlink($path)) $removedFiles++;
}

fwrite(STDOUT, "Transferts abandonnés supprimés : {$removedTransfers}; fichiers temporaires supprimés : {$removedFiles}.\n");

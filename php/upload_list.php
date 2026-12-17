<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/init.php';

if (!Auth::isLoggedIn()) JsonResponse::error('Connexion requise', 401);
if ($_SERVER['REQUEST_METHOD'] !== 'GET') JsonResponse::error('Méthode non autorisée', 405);
$userId = (int)$_SESSION['user_id'];
session_write_close();
$now = time();
$transfers = [];
$pattern = rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $userId . '_*.meta';
foreach (glob($pattern) ?: [] as $path) {
    if (!preg_match('/^\d+_([a-f0-9]{32,64})\.meta$/D', basename($path), $match)) continue;
    $id = $match[1];
    $paths = UploadStorage::paths($userId, $id);
    $meta = UploadStorage::readJson($path);
    if (!in_array($meta['state'] ?? '', ['receiving', 'failed'], true)
        || is_file($paths['cancel']) || is_file($paths['done'])) continue;
    $updated = max((int)$meta['updated_at'], (int)@filemtime($path));
    $remaining = $updated + UPLOAD_RESUME_TTL - $now;
    if ($remaining <= 0) continue;
    try {
        $name = CryptoManager::decryptName($meta['encrypted_original_name'], 'upload:' . $userId . ':' . $id);
        if (!isset($meta['name_encoding'])) $name = rawurldecode($name);
    } catch (Throwable) {
        $name = null;
    }
    $transfer = $meta['transfer'];
    $transfers[] = [
        'id' => $id, 'name' => $name, 'size' => (int)$transfer['file_size'],
        'folderId' => (int)$transfer['folder_id'], 'totalChunks' => (int)$transfer['total_chunks'],
        'received' => count(glob($paths['prefix'] . '*.sha256') ?: []),
        'remaining' => $remaining,
    ];
}
JsonResponse::success(['transfers' => $transfers]);

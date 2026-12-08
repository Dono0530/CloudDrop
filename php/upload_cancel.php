<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/UploadStorage.php';

if (!Auth::isLoggedIn()) JsonResponse::error('Connexion requise', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    JsonResponse::error('Méthode non autorisée', 405);
}
if (!Auth::validateCsrf((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) JsonResponse::error('Jeton de sécurité invalide', 403);
try {
    $input = json_decode((string)file_get_contents('php://input', false, null, 0, 2048), true, 16, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    JsonResponse::error('Identifiant de transfert invalide', 400);
}
$fileId = strtolower((string)(is_array($input) ? ($input['file_id'] ?? '') : ''));
if (!preg_match('/^[a-f0-9]{32,64}$/D', $fileId)) JsonResponse::error('Identifiant de transfert invalide', 400);

$userId = (int)$_SESSION['user_id'];
try {
    UploadStorage::ensureDirectories();
    $paths = UploadStorage::paths($userId, $fileId);
} catch (Throwable) {
    JsonResponse::error('Transfert introuvable', 404);
}
if (is_file($paths['done'])) JsonResponse::success(['cancelled' => false, 'state' => 'complete']);
if (is_link($paths['meta'])) JsonResponse::error('Transfert introuvable', 404);
$marker = @fopen($paths['cancel'], 'xb');
if ($marker === false && !is_file($paths['cancel'])) JsonResponse::error('Impossible d’annuler le transfert', 500);
if (is_resource($marker)) {
    fwrite($marker, (string)time());
    fflush($marker);
    fclose($marker);
    @chmod($paths['cancel'], 0600);
}
$lock = UploadStorage::lock($paths['lock']);
if ($lock !== false) {
    $removeFinalizerPart = static function () use ($userId, $fileId): void {
        $uploadDirectory = realpath(UPLOAD_DIR);
        if ($uploadDirectory === false) return;
        $partPath = rtrim($uploadDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part';
        if (is_file($partPath) && !is_link($partPath)) @unlink($partPath);
    };
    $meta = UploadStorage::readJson($paths['meta']);
    if (is_array($meta)) {
        UploadStorage::removeTransferFiles($paths['prefix']);
        $removeFinalizerPart();
        @unlink($paths['meta']);
        @unlink($paths['cancel']);
    } else {
        UploadStorage::removeTransferFiles($paths['prefix']);
        $removeFinalizerPart();
        if (is_file($paths['meta']) && !is_link($paths['meta'])) @unlink($paths['meta']);
        @unlink($paths['cancel']);
    }
    UploadStorage::moveLegacyLock($paths['prefix'] . 'lock');
    foreach (glob($paths['prefix'] . '*.lock') ?: [] as $legacyTransferLock) {
        UploadStorage::moveLegacyLock($legacyTransferLock);
    }
    $remainingTransfers = glob(rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $userId . '_*.meta') ?: [];
    if ($remainingTransfers === []) {
        UploadStorage::moveLegacyLock(rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $userId . '.lock');
        foreach (glob(rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_chunk_slot_*.lock') ?: [] as $legacyUserSlotLock) {
            UploadStorage::moveLegacyLock($legacyUserSlotLock);
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}
JsonResponse::success(['cancelled' => true, 'state' => 'cancelling']);

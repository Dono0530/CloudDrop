<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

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
$v2Pilot = in_array($userId, UPLOAD_V2_USERS, true);
if ($v2Pilot && session_status() === PHP_SESSION_ACTIVE) session_write_close();
try {
    UploadStorage::ensureDirectories();
    $paths = UploadStorage::paths($userId, $fileId);
} catch (Throwable) {
    JsonResponse::error('Transfert introuvable', 404);
}
if (is_file($paths['done'])) JsonResponse::success(['cancelled' => false, 'state' => 'complete']);
if (is_link($paths['meta'])) JsonResponse::error('Transfert introuvable', 404);
$userLock = UploadStorage::lock($paths['user_lock']);
if (!$userLock) JsonResponse::error('Annulation indisponible', 503);
$marker = @fopen($paths['cancel'], 'xb');
if ($marker === false && !is_file($paths['cancel'])) JsonResponse::error('Impossible d’annuler le transfert', 500);
if (is_resource($marker)) {
    fwrite($marker, (string)time());
    fflush($marker);
    fclose($marker);
    @chmod($paths['cancel'], 0600);
}
// Le marqueur bloque aussi les requêtes déjà parties du navigateur.
$slots = [];
for ($slot = 0; $slot < UPLOAD_CHUNK_CONCURRENCY; $slot++) {
    $handle = UploadStorage::lock(UploadStorage::transferChunkSlotLockPath($userId, $fileId, $slot));
    if (!$handle) JsonResponse::error('Annulation indisponible', 503);
    $slots[] = $handle;
}
$lock = UploadStorage::lock($paths['lock']);
if (!$lock) JsonResponse::error('Annulation indisponible', 503);
clearstatcache();
if (is_file($paths['done'])) JsonResponse::success(['cancelled' => false, 'state' => 'complete']);
UploadStorage::removeTransferFiles($paths['prefix']);
$part = rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part';
foreach ([$part, $paths['meta']] as $path) {
    if (is_file($path) && !is_link($path) && !@unlink($path)) {
        JsonResponse::error('Suppression incomplète. Réessayez.', 500);
    }
}
JsonResponse::success(['cancelled' => true, 'state' => 'cancelled']);

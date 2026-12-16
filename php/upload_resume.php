<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/UploadPolicy.php';
require_once __DIR__ . '/../includes/UploadStorage.php';
require_once __DIR__ . '/../includes/UploadFinalizer.php';

function upload_resume_response(int $status, array $payload): void
{
    JsonResponse::send($payload, $status);
}

if (!Auth::isLoggedIn()) upload_resume_response(401, ['success' => false, 'error' => 'Connexion requise']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    upload_resume_response(405, ['success' => false, 'error' => 'Méthode non autorisée']);
}
if (!Auth::validateCsrf((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    upload_resume_response(403, ['success' => false, 'error' => 'Jeton de sécurité invalide. Rechargez la page.']);
}

try {
    $input = json_decode((string)file_get_contents('php://input', false, null, 0, 8192), true, 32, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    upload_resume_response(400, ['success' => false, 'error' => 'Données de reprise invalides']);
}
if (!is_array($input)) upload_resume_response(400, ['success' => false, 'error' => 'Données de reprise invalides']);

$fileId = strtolower((string)($input['file_id'] ?? ''));
$fileSize = filter_var($input['file_size'] ?? null, FILTER_VALIDATE_INT);
$totalChunks = filter_var($input['total_chunks'] ?? null, FILTER_VALIDATE_INT);
$folderId = filter_var($input['folder_id'] ?? null, FILTER_VALIDATE_INT);
$originalName = (string)($input['name'] ?? '');
$nameInfo = UploadPolicy::validateName($originalName);
if (is_array($nameInfo)) $originalName = $nameInfo['name'];

if ($fileSize === false || $totalChunks === false || $folderId === false
    || !preg_match('/^[a-f0-9]{32,64}$/D', $fileId)
    || $originalName === '' || !preg_match('//u', $originalName) || strlen($originalName) > 255
    || !is_array($nameInfo) || $fileSize < 1 || $fileSize > MAX_FILE_SIZE || $totalChunks < 1
    || $totalChunks !== (int)ceil($fileSize / CHUNK_SIZE)
    || $totalChunks > (int)ceil(MAX_FILE_SIZE / CHUNK_SIZE) || $folderId < 0) {
    upload_resume_response(400, ['success' => false, 'error' => 'Données de reprise invalides']);
}
$userId = (int)$_SESSION['user_id'];
$v2Pilot = in_array($userId, UPLOAD_V2_USERS, true);
if ($v2Pilot && session_status() === PHP_SESSION_ACTIVE) session_write_close();
$fileManager = new FileManager();
if ($folderId > 0 && !$fileManager->canWriteFolder($folderId, $userId)) {
    upload_resume_response(403, ['success' => false, 'error' => 'Dossier non autorisé']);
}
try {
    UploadStorage::ensureDirectories();
    $paths = UploadStorage::paths($userId, $fileId);
} catch (Throwable) {
    upload_resume_response(404, ['success' => false, 'error' => 'Aucun transfert à reprendre']);
}

$transferData = [
    'file_size' => $fileSize,
    'total_chunks' => $totalChunks,
    'folder_id' => $folderId,
    'original_name_hash' => hash('sha256', $originalName),
];
$now = time();
if (is_file($paths['done'])) {
    $done = UploadStorage::readJson($paths['done']);
    if (is_array($done) && ($done['transfer'] ?? null) === $transferData && is_array($done['response'] ?? null)) {
        upload_resume_response(200, ['success' => true, 'complete' => true, 'response' => $done['response'], 'state' => 'complete']);
    }
    upload_resume_response(409, ['success' => false, 'error' => 'Les paramètres du transfert ont changé']);
}
if (!is_file($paths['meta']) || is_link($paths['meta'])) {
    upload_resume_response(404, ['success' => false, 'error' => 'Aucun transfert à reprendre']);
}
$meta = UploadStorage::readJson($paths['meta']);
if (!is_array($meta) || ($meta['transfer'] ?? null) !== $transferData) {
    upload_resume_response(409, ['success' => false, 'error' => 'Les paramètres du transfert ont changé']);
}
$lastActivity = max((int)($meta['updated_at'] ?? 0), (int)@filemtime($paths['meta']));
if ($now - $lastActivity > UPLOAD_RESUME_TTL) {
    UploadStorage::removeTransferFiles($paths['prefix']);
    @unlink($paths['meta']);
    upload_resume_response(410, ['success' => false, 'error' => 'La fenêtre de reprise de 24 heures a expiré', 'expired' => true]);
}
if (is_file($paths['cancel']) || ($meta['state'] ?? '') === 'cancelled') {
    upload_resume_response(200, ['success' => true, 'complete' => false, 'state' => 'cancelled', 'received_chunks' => []]);
}
if (($meta['state'] ?? '') === 'failed' && UploadFinalizer::recoverFailed($userId, $fileId)) {
    $meta = UploadStorage::readJson($paths['meta']) ?? $meta;
}

$compact = ($input['protocol'] ?? 1) === 2 && ($meta['protocol'] ?? 1) === 2;
if (($meta['chunk_size'] ?? CHUNK_SIZE) !== CHUNK_SIZE) {
    upload_resume_response(409, ['success' => false, 'error' => 'Découpage du transfert incompatible.']);
}
$receivedChunks = [];
$packed = '';
$receivedCount = 0;
for ($index = 0; $index < $totalChunks; $index++) {
    $chunkPath = $paths['prefix'] . $index;
    $digest = UploadStorage::chunkDigest($chunkPath);
    if ($digest === null) continue;
    $receivedCount++;
    if ($compact) $packed .= pack('N', $index) . hex2bin($digest);
    else $receivedChunks[] = ['index' => $index, 'sha256' => $digest];
}

// Only the request that commits this transition may dispatch the job.
$dispatch = false;
if (($meta['state'] ?? '') === 'receiving' && $receivedCount === $totalChunks && !is_file($paths['cancel'])) {
    $lock = UploadStorage::lock($paths['lock'], true);
    if ($lock !== false) {
        $freshMeta = UploadStorage::readJson($paths['meta']);
        if (is_array($freshMeta) && ($freshMeta['transfer'] ?? null) === $transferData
            && ($freshMeta['state'] ?? '') === 'receiving' && !is_file($paths['cancel'])) {
            $freshMeta['state'] = 'queued';
            $freshMeta['phase'] = 'queued';
            $freshMeta['progress_percent'] = 90;
            $freshMeta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $freshMeta);
            $meta = $freshMeta;
            $dispatch = true;
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

if ($dispatch) {
    try {
        UploadFinalizer::dispatch($userId, $fileId, $fileSize);
    } catch (Throwable $e) {
        UploadFinalizer::defer($userId, $fileId, $e->getMessage());
    }
}

upload_resume_response(200, [
    'success' => true,
    'complete' => false,
    'state' => (string)($meta['state'] ?? 'receiving'),
    'phase' => (string)($meta['phase'] ?? ($meta['state'] ?? 'receiving')),
    'error' => is_string($meta['error'] ?? null) ? $meta['error'] : null,
    'received_chunks' => $receivedChunks,
    'protocol' => $meta['protocol'] ?? 1,
    'packed_chunks' => $compact ? base64_encode($packed) : null,
    'progress_chunks' => max(0, (int)($meta['progress_chunks'] ?? 0)),
    'expires_at' => $lastActivity + UPLOAD_RESUME_TTL,
    'updated_at' => (int)($meta['updated_at'] ?? 0),
    'retry_after' => (int)($meta['retry_after'] ?? 0),
]);

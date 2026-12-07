<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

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
$originalName = basename(str_replace('\\', '/', (string)($input['name'] ?? '')));
$originalName = trim(preg_replace('/[\\x00-\\x1F\\x7F]/u', '', $originalName) ?? '');
$nameInfo = UploadPolicy::validateName($originalName);

if ($fileSize === false || $totalChunks === false || $folderId === false
    || !preg_match('/^[a-f0-9]{32,64}$/D', $fileId)
    || $originalName === '' || !preg_match('//u', $originalName) || strlen($originalName) > 1020
    || !is_array($nameInfo) || $fileSize < 1 || $fileSize > MAX_FILE_SIZE || $totalChunks < 1
    || $totalChunks !== (int)ceil($fileSize / CHUNK_SIZE)
    || $totalChunks > (int)ceil(MAX_FILE_SIZE / CHUNK_SIZE) || $folderId < 0) {
    upload_resume_response(400, ['success' => false, 'error' => 'Données de reprise invalides']);
}
if (function_exists('mb_substr')) $originalName = mb_substr($originalName, 0, 255, 'UTF-8');
else $originalName = preg_replace('/^(.{0,255}).*$/us', '$1', $originalName) ?? '';

$userId = (int)$_SESSION['user_id'];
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

$receivedChunks = [];
for ($index = 0; $index < $totalChunks; $index++) {
    $chunkPath = $paths['prefix'] . $index;
    $digestPath = $chunkPath . '.sha256';
    if (!is_file($chunkPath) || is_link($chunkPath) || !is_file($digestPath) || is_link($digestPath)) continue;
    $digest = trim((string)@file_get_contents($digestPath, false, null, 0, 65));
    if (preg_match('/^[a-f0-9]{64}$/D', $digest)) $receivedChunks[] = ['index' => $index, 'sha256' => $digest];
}

// Reconcile a crash after the last chunk was persisted but before it was queued.
if (($meta['state'] ?? '') === 'receiving' && count($receivedChunks) === $totalChunks && !is_file($paths['cancel'])) {
    $lock = UploadStorage::lock($paths['lock'], true);
    if ($lock !== false) {
        $freshMeta = UploadStorage::readJson($paths['meta']);
        if (is_array($freshMeta) && ($freshMeta['transfer'] ?? null) === $transferData
            && ($freshMeta['state'] ?? '') === 'receiving' && !is_file($paths['cancel'])) {
            $freshMeta['state'] = 'queued';
            $freshMeta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $freshMeta);
            $meta = $freshMeta;
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

upload_resume_response(200, [
    'success' => true,
    'complete' => false,
    'state' => (string)($meta['state'] ?? 'receiving'),
    'phase' => (string)($meta['phase'] ?? ($meta['state'] ?? 'receiving')),
    'error' => is_string($meta['error'] ?? null) ? $meta['error'] : null,
    'received_chunks' => $receivedChunks,
    'progress_chunks' => max(0, (int)($meta['progress_chunks'] ?? 0)),
    'expires_at' => $lastActivity + UPLOAD_RESUME_TTL,
    'updated_at' => (int)($meta['updated_at'] ?? 0),
    'retry_after' => (int)($meta['retry_after'] ?? 0),
]);

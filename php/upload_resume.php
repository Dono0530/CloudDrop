<?php
declare(strict_types=1);

/** Retourne les morceaux reçus d'un upload interrompu, pour le reprendre sans exposer de transfert tiers. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';

/** @param array<string, mixed> $payload */
function upload_resume_response(int $status, array $payload): void {
    JsonResponse::send($payload, $status);
}

/** Supprime uniquement les éléments temporairement associés à un transfert validé. */
function remove_interrupted_upload(string $prefix, string $metaPath, string $donePath): void {
    foreach (glob($prefix . '*') ?: [] as $chunkPath) {
        if (is_file($chunkPath) && !is_link($chunkPath)) @unlink($chunkPath);
    }
    if (is_file($metaPath) && !is_link($metaPath)) @unlink($metaPath);
    if (is_file($donePath) && !is_link($donePath)) @unlink($donePath);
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
$originalName = is_string($input['name'] ?? null) ? (string)$input['name'] : '';
$originalName = basename(str_replace('\\', '/', $originalName));
$originalName = trim(preg_replace('/[\\x00-\\x1F\\x7F]/u', '', $originalName) ?? '');

if ($fileSize === false || $totalChunks === false || $folderId === false
    || !preg_match('/^[a-f0-9]{32}$/D', $fileId)
    || $originalName === '' || !preg_match('//u', $originalName) || strlen($originalName) > 1020
    || $fileSize < 1 || $fileSize > MAX_FILE_SIZE || $totalChunks < 1
    || $totalChunks !== (int)ceil($fileSize / CHUNK_SIZE)
    || $totalChunks > (int)ceil(MAX_FILE_SIZE / CHUNK_SIZE) || $folderId < 0
) {
    upload_resume_response(400, ['success' => false, 'error' => 'Données de reprise invalides']);
}
if (function_exists('mb_substr')) {
    $originalName = mb_substr($originalName, 0, 255, 'UTF-8');
} else {
    $originalName = preg_replace('/^(.{0,255}).*$/us', '$1', $originalName) ?? '';
}
if ($originalName === '') upload_resume_response(400, ['success' => false, 'error' => 'Nom de fichier invalide']);

$userId = (int)$_SESSION['user_id'];
$fm = new FileManager();
if ($folderId > 0 && !$fm->canWriteFolder($folderId, $userId)) {
    upload_resume_response(403, ['success' => false, 'error' => 'Dossier non autorisé']);
}

$tempDir = rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if (!is_dir($tempDir)) upload_resume_response(404, ['success' => false, 'error' => 'Aucun transfert à reprendre']);
$tempPrefix = $tempDir . $userId . '_' . $fileId . '_';
$metaPath = $tempDir . $userId . '_' . $fileId . '.meta';
$donePath = $tempDir . $userId . '_' . $fileId . '.done';
$lockPath = $tempDir . $userId . '.lock';
if (is_link($lockPath) || is_link($metaPath) || is_link($donePath)) {
    upload_resume_response(500, ['success' => false, 'error' => 'Stockage temporaire invalide']);
}

$lockHandle = fopen($lockPath, 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
    if (is_resource($lockHandle)) fclose($lockHandle);
    upload_resume_response(503, ['success' => false, 'error' => 'Transfert temporairement indisponible']);
}

$transferData = [
    'file_size' => $fileSize,
    'total_chunks' => $totalChunks,
    'folder_id' => $folderId,
    'original_name_hash' => hash('sha256', $originalName),
];
$now = time();
$releaseLock = static function () use ($lockHandle): void {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
};

foreach ([$metaPath, $donePath] as $path) {
    if (is_file($path) && !is_link($path) && $now - (int)filemtime($path) > UPLOAD_RESUME_TTL) {
        remove_interrupted_upload($tempPrefix, $metaPath, $donePath);
        $releaseLock();
        upload_resume_response(410, ['success' => false, 'error' => 'La fenêtre de reprise de cinq minutes a expiré', 'expired' => true]);
    }
}

if (is_file($donePath)) {
    $done = json_decode((string)file_get_contents($donePath, false, null, 0, 8192), true);
    $releaseLock();
    if (is_array($done) && ($done['transfer'] ?? null) === $transferData && is_array($done['response'] ?? null)) {
        upload_resume_response(200, ['success' => true, 'complete' => true, 'response' => $done['response']]);
    }
    upload_resume_response(409, ['success' => false, 'error' => 'Les paramètres du transfert ont changé']);
}

if (!is_file($metaPath)) {
    $releaseLock();
    upload_resume_response(404, ['success' => false, 'error' => 'Aucun transfert à reprendre']);
}
$meta = json_decode((string)file_get_contents($metaPath, false, null, 0, 8192), true);
if (!is_array($meta) || ($meta['transfer'] ?? null) !== $transferData) {
    $releaseLock();
    upload_resume_response(409, ['success' => false, 'error' => 'Les paramètres du transfert ont changé']);
}

$receivedChunks = [];
for ($index = 0; $index < $totalChunks; $index++) {
    $chunkPath = $tempPrefix . $index;
    if (is_file($chunkPath) && !is_link($chunkPath)) $receivedChunks[] = $index;
}
$expiresAt = (int)filemtime($metaPath) + UPLOAD_RESUME_TTL;
$releaseLock();
upload_resume_response(200, [
    'success' => true,
    'complete' => false,
    'received_chunks' => $receivedChunks,
    'expires_at' => $expiresAt,
]);

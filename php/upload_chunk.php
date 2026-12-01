<?php
declare(strict_types=1);

/** Réceptionne un chunk, vérifie les droits et assemble le fichier validé. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/UploadPolicy.php';

function upload_response(int $status, array $payload): void {
    JsonResponse::send($payload, $status);
}

if (!Auth::isLoggedIn()) upload_response(401, ['success' => false, 'error' => 'Connexion requise']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    upload_response(405, ['success' => false, 'error' => 'Méthode non autorisée']);
}
if (!Auth::validateCsrf((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    upload_response(403, ['success' => false, 'error' => 'Jeton de sécurité invalide. Rechargez la page.']);
}

$chunkIndex = filter_var($_SERVER['HTTP_X_CHUNK_INDEX'] ?? null, FILTER_VALIDATE_INT);
$totalChunks = filter_var($_SERVER['HTTP_X_TOTAL_CHUNKS'] ?? null, FILTER_VALIDATE_INT);
$fileSize = filter_var($_SERVER['HTTP_X_FILE_SIZE'] ?? null, FILTER_VALIDATE_INT);
$fileId = strtolower((string)($_SERVER['HTTP_X_FILE_ID'] ?? ''));
$folderId = filter_var($_SERVER['HTTP_X_FOLDER_ID'] ?? '0', FILTER_VALIDATE_INT);
$isPublicHeader = (string)($_SERVER['HTTP_X_FILE_PUBLIC'] ?? '0');
$encodedName = (string)($_SERVER['HTTP_X_FILE_NAME'] ?? '');
$originalName = basename(str_replace('\\', '/', rawurldecode($encodedName)));
$originalName = trim(preg_replace('/[\\x00-\\x1F\\x7F]/u', '', $originalName) ?? '');

if ($chunkIndex === false || $totalChunks === false || $fileSize === false || $folderId === false
    || !preg_match('/^[a-f0-9]{32}$/D', $fileId)
    || $originalName === '' || !preg_match('//u', $originalName)
    || strlen($originalName) > 1020
    || !in_array($isPublicHeader, ['0', '1'], true)) {
    upload_response(400, ['success' => false, 'error' => 'Données de fichier invalides']);
}
if ($fileSize < 1 || $fileSize > MAX_FILE_SIZE || $totalChunks < 1
    || $totalChunks !== (int)ceil($fileSize / CHUNK_SIZE)
    || $totalChunks > (int)ceil(MAX_FILE_SIZE / CHUNK_SIZE)
    || $chunkIndex < 0 || $chunkIndex >= $totalChunks || $folderId < 0) {
    upload_response(400, ['success' => false, 'error' => 'Taille ou découpage du fichier invalide']);
}
if (function_exists('mb_substr')) {
    $originalName = mb_substr($originalName, 0, 255, 'UTF-8');
} else {
    $originalName = preg_replace('/^(.{0,255}).*$/us', '$1', $originalName) ?? '';
}
if ($originalName === '') upload_response(400, ['success' => false, 'error' => 'Nom de fichier invalide']);

$extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
$segments = array_slice(explode('.', strtolower($originalName)), 1);
foreach ($segments as $segment) {
    if (in_array($segment, DANGEROUS_EXTENSIONS, true)) {
        upload_response(403, ['success' => false, 'error' => 'Type de fichier non autorisé']);
    }
}
if (!UploadPolicy::extensionAllowed($extension)) {
    upload_response(403, ['success' => false, 'error' => 'Type de fichier non autorisé']);
}

$expectedChunkSize = min(CHUNK_SIZE, $fileSize - ($chunkIndex * CHUNK_SIZE));
$rawBody = file_get_contents('php://input', false, null, 0, CHUNK_SIZE + 1);
if (!is_string($rawBody) || strlen($rawBody) !== $expectedChunkSize) {
    upload_response(400, ['success' => false, 'error' => 'Taille de morceau invalide']);
}

$userId = (int)$_SESSION['user_id'];
$fm = new FileManager();
if ($folderId > 0 && !$fm->canWriteFolder($folderId, $userId, Auth::isAdmin())) {
    upload_response(403, ['success' => false, 'error' => 'Dossier non autorisé']);
}

$uploadDir = rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$tempDir = rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
foreach ([$uploadDir, $tempDir] as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        upload_response(500, ['success' => false, 'error' => 'Stockage indisponible']);
    }
}
@chmod($tempDir, 0700);
$tempPrefix = $tempDir . $userId . '_' . $fileId . '_';
$metaPath = $tempDir . $userId . '_' . $fileId . '.meta';
$donePath = $tempDir . $userId . '_' . $fileId . '.done';
$lockPath = $tempDir . $userId . '.lock';
if (is_link($lockPath) || is_link($metaPath) || is_link($donePath)) {
    upload_response(500, ['success' => false, 'error' => 'Stockage temporaire invalide']);
}
$lockHandle = fopen($lockPath, 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
    if (is_resource($lockHandle)) fclose($lockHandle);
    upload_response(503, ['success' => false, 'error' => 'Transfert temporairement indisponible']);
}

$now = time();
foreach (glob($tempDir . $userId . '_*.meta') ?: [] as $staleMeta) {
    if (is_file($staleMeta) && !is_link($staleMeta) && $now - (int)filemtime($staleMeta) > UPLOAD_SESSION_TTL) {
        $base = substr($staleMeta, 0, -5);
        foreach (glob($base . '_*') ?: [] as $staleChunk) {
            if (is_file($staleChunk) && !is_link($staleChunk)) @unlink($staleChunk);
        }
        @unlink($staleMeta);
    }
}
foreach (glob($tempDir . $userId . '_*.done') ?: [] as $staleDone) {
    if (is_file($staleDone) && !is_link($staleDone) && $now - (int)filemtime($staleDone) > UPLOAD_SESSION_TTL) @unlink($staleDone);
}
$transferData = [
    'file_size' => $fileSize,
    'total_chunks' => $totalChunks,
    'folder_id' => $folderId,
    'is_public' => $isPublicHeader === '1',
    'original_name' => $originalName,
];
if (is_file($donePath)) {
    $done = json_decode((string)file_get_contents($donePath), true);
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    if (is_array($done) && ($done['transfer'] ?? null) === $transferData && is_array($done['response'] ?? null)) {
        upload_response(200, $done['response']);
    }
    upload_response(409, ['success' => false, 'error' => 'Identifiant de transfert déjà utilisé']);
}

if (is_file($metaPath)) {
    $meta = json_decode((string)file_get_contents($metaPath), true);
    if (!is_array($meta) || ($meta['transfer'] ?? null) !== $transferData) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        upload_response(409, ['success' => false, 'error' => 'Les paramètres du transfert ont changé']);
    }
} else {
    $activeMetaPaths = array_values(array_filter(
        glob($tempDir . $userId . '_*.meta') ?: [],
        static fn(string $path): bool => is_file($path) && !is_link($path)
    ));
    if (count($activeMetaPaths) >= UPLOAD_CONCURRENT_LIMIT) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        upload_response(429, ['success' => false, 'error' => 'Nombre maximal de transferts simultanés atteint']);
    }

    $reservedBytes = 0;
    foreach ($activeMetaPaths as $activeMetaPath) {
        $activeMetaJson = @file_get_contents($activeMetaPath, false, null, 0, 8192);
        $activeMeta = is_string($activeMetaJson) ? json_decode($activeMetaJson, true) : null;
        $reservedSize = is_array($activeMeta)
            ? filter_var($activeMeta['transfer']['file_size'] ?? null, FILTER_VALIDATE_INT)
            : false;
        if ($reservedSize !== false && $reservedSize > 0 && $reservedSize <= MAX_FILE_SIZE) {
            $reservedBytes += $reservedSize;
        }
    }
    $usedBytes = $fm->getUserStorageUsage($userId);
    if ($usedBytes + $reservedBytes + $fileSize > USER_STORAGE_QUOTA) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        upload_response(413, [
            'success' => false,
            'error' => 'Quota de stockage atteint (' . FileManager::formatBytes(USER_STORAGE_QUOTA) . '). Supprimez des fichiers avant d’en envoyer d’autres.',
        ]);
    }

    $meta = ['created_at' => $now, 'transfer' => $transferData];
    if (file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        upload_response(500, ['success' => false, 'error' => 'Impossible de préparer le transfert']);
    }
    @chmod($metaPath, 0600);
}
if (!touch($metaPath)) {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    upload_response(500, ['success' => false, 'error' => 'Impossible de renouveler la réservation du transfert']);
}
flock($lockHandle, LOCK_UN);
fclose($lockHandle);

$tempFile = $tempPrefix . $chunkIndex;
if (file_put_contents($tempFile, $rawBody, LOCK_EX) !== $expectedChunkSize) {
    upload_response(500, ['success' => false, 'error' => 'Erreur de sauvegarde du morceau']);
}
@chmod($tempFile, 0600);
if ($chunkIndex !== $totalChunks - 1) {
    upload_response(200, ['success' => true, 'complete' => false, 'chunkIndex' => $chunkIndex]);
}

for ($i = 0; $i < $totalChunks; $i++) {
    $chunkPath = $tempPrefix . $i;
    if (!is_file($chunkPath) || is_link($chunkPath)) {
        upload_response(400, ['success' => false, 'error' => 'Morceaux manquants (morceau ' . $i . ')']);
    }
}
$realUploadDir = realpath($uploadDir);
if ($realUploadDir === false) upload_response(500, ['success' => false, 'error' => 'Stockage indisponible']);
$realUploadDir .= DIRECTORY_SEPARATOR;
$storageName = bin2hex(random_bytes(32)) . ($extension !== '' ? '.' . $extension : '');
$finalPath = $realUploadDir . $storageName;
$finalFile = fopen($finalPath, 'xb');
if ($finalFile === false) upload_response(500, ['success' => false, 'error' => 'Impossible de créer le fichier final']);
@chmod($finalPath, 0600);

$written = 0;
$assemblyFailed = false;
for ($i = 0; $i < $totalChunks; $i++) {
    $chunkPath = $tempPrefix . $i;
    $chunkHandle = fopen($chunkPath, 'rb');
    if ($chunkHandle === false) {
        $assemblyFailed = true;
        break;
    }
    $expectedLength = min(CHUNK_SIZE, $fileSize - ($i * CHUNK_SIZE));
    $chunkWritten = stream_copy_to_stream($chunkHandle, $finalFile, $expectedLength);
    fclose($chunkHandle);
    if ($chunkWritten !== $expectedLength) {
        $assemblyFailed = true;
        break;
    }
    $written += $chunkWritten;
}
fclose($finalFile);
if ($assemblyFailed || $written !== $fileSize || filesize($finalPath) !== $fileSize) {
    @unlink($finalPath);
    upload_response(500, ['success' => false, 'error' => 'Assemblage du fichier incomplet']);
}
if (!UploadPolicy::mimeAllowed($finalPath, $extension)) {
    @unlink($finalPath);
    foreach (glob($tempPrefix . '*') ?: [] as $chunkPath) if (is_file($chunkPath) && !is_link($chunkPath)) @unlink($chunkPath);
    @unlink($metaPath);
    upload_response(415, ['success' => false, 'error' => 'Le contenu du fichier ne correspond pas à son extension']);
}

try {
    $record = $fm->recordUpload($storageName, $userId, $written, $originalName, $folderId, $isPublicHeader === '1');
} catch (Throwable $e) {
    @unlink($finalPath);
    error_log('CloudDrop upload record failed: ' . $e->getMessage());
    upload_response(500, ['success' => false, 'error' => 'Enregistrement du fichier impossible']);
}
$response = [
    'success' => true,
    'complete' => true,
    'fileName' => $originalName,
    'fileSize' => $written,
    'fileId' => $record['id'] ?? null,
];
file_put_contents($donePath, json_encode(['transfer' => $transferData, 'response' => $response], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
@chmod($donePath, 0600);
foreach (glob($tempPrefix . '*') ?: [] as $chunkPath) if (is_file($chunkPath) && !is_link($chunkPath)) @unlink($chunkPath);
@unlink($metaPath);
upload_response(200, $response);

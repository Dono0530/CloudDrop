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
require_once __DIR__ . '/../includes/CryptoManager.php';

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
$encodedName = (string)($_SERVER['HTTP_X_FILE_NAME'] ?? '');
$originalName = basename(str_replace('\\', '/', rawurldecode($encodedName)));
$originalName = trim(preg_replace('/[\\x00-\\x1F\\x7F]/u', '', $originalName) ?? '');

if ($chunkIndex === false || $totalChunks === false || $fileSize === false || $folderId === false
    || !preg_match('/^[a-f0-9]{32}$/D', $fileId)
    || $originalName === '' || !preg_match('//u', $originalName)
    || strlen($originalName) > 1020
) {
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
    if (UploadPolicy::isForbiddenExtension($segment)) {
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
if ($folderId > 0 && !$fm->canWriteFolder($folderId, $userId)) {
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
    if (is_file($staleMeta) && !is_link($staleMeta) && $now - (int)filemtime($staleMeta) > UPLOAD_RESUME_TTL) {
        $base = substr($staleMeta, 0, -5);
        foreach (glob($base . '_*') ?: [] as $staleChunk) {
            if (is_file($staleChunk) && !is_link($staleChunk)) @unlink($staleChunk);
        }
        @unlink($staleMeta);
    }
}
foreach (glob($tempDir . $userId . '_*.done') ?: [] as $staleDone) {
    if (is_file($staleDone) && !is_link($staleDone) && $now - (int)filemtime($staleDone) > UPLOAD_RESUME_TTL) @unlink($staleDone);
}
$transferData = [
    'file_size' => $fileSize,
    'total_chunks' => $totalChunks,
    'folder_id' => $folderId,
    // Le fichier .meta reste sur disque pendant l'upload : il ne conserve pas le nom en clair.
    'original_name_hash' => hash('sha256', $originalName),
];
$uploadCryptoContext = 'upload:' . $userId . ':' . $fileId;
$encryptionRequired = CryptoManager::isRequired();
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

    // Le stockage par chunks conserve temporairement l'envoi complet avant
    // de créer le fichier final. Refuser avant le premier octet évite un
    // transfert partiel et des erreurs d'écriture peu compréhensibles.
    $temporaryBytes = $fileSize + ($encryptionRequired ? (36 * $totalChunks) : 0);
    $finalBytes = $fileSize + ($encryptionRequired
        ? (32 + (16 * (int)ceil($fileSize / ENCRYPTION_BLOCK_SIZE)))
        : 0);
    $requiredBytes = $temporaryBytes + $finalBytes + 1048576;
    $freeBytes = disk_free_space($tempDir);
    if ($freeBytes === false || $freeBytes < $requiredBytes) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        upload_response(507, [
            'success' => false,
            'error' => 'Espace disque insuffisant pour ce transfert. Libérez au moins ' . FileManager::formatBytes($requiredBytes) . ' sur le serveur.',
        ]);
    }

    $meta = ['created_at' => $now, 'transfer' => $transferData];
    if ($encryptionRequired) {
        $uploadKey = CryptoManager::newDataKey($uploadCryptoContext);
        $meta['crypto'] = ['wrapped_dek' => $uploadKey['wrapped_dek'], 'version' => 1];
    }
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

$temporaryDek = null;
if ($encryptionRequired) {
    $wrappedTemporaryDek = $meta['crypto']['wrapped_dek'] ?? null;
    if (!is_string($wrappedTemporaryDek) || $wrappedTemporaryDek === '') {
        upload_response(500, ['success' => false, 'error' => 'Métadonnées de chiffrement du transfert invalides']);
    }
    try {
        $temporaryDek = CryptoManager::unwrapDataKey($wrappedTemporaryDek, $uploadCryptoContext);
    } catch (Throwable $e) {
        error_log('CloudDrop upload temporary key failure: ' . $e->getMessage());
        upload_response(500, ['success' => false, 'error' => 'Clé de chiffrement du transfert indisponible']);
    }
}

$tempFile = $tempPrefix . $chunkIndex;
$chunkPayload = $encryptionRequired
    ? CryptoManager::encryptTemporaryChunk($rawBody, (string)$temporaryDek, $uploadCryptoContext, (int)$chunkIndex)
    : $rawBody;
$freeBytes = disk_free_space($tempDir);
if ($freeBytes === false || $freeBytes < strlen($chunkPayload) + 1048576) {
    upload_response(507, ['success' => false, 'error' => 'Espace disque insuffisant pour enregistrer ce morceau. Libérez de l’espace puis réessayez.']);
}
if (file_put_contents($tempFile, $chunkPayload, LOCK_EX) !== strlen($chunkPayload)) {
    upload_response(500, ['success' => false, 'error' => 'Erreur de sauvegarde du morceau']);
}
@chmod($tempFile, 0600);
// La date de l'envoi effectif sert de référence pour la fenêtre de reprise.
if (!touch($metaPath)) {
    upload_response(500, ['success' => false, 'error' => 'Impossible de renouveler la réservation du transfert']);
}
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
$finalBytes = $fileSize + ($encryptionRequired
    ? (32 + (16 * (int)ceil($fileSize / ENCRYPTION_BLOCK_SIZE)))
    : 0);
$freeBytes = disk_free_space($realUploadDir);
if ($freeBytes === false || $freeBytes < $finalBytes + 1048576) {
    upload_response(507, ['success' => false, 'error' => 'Espace disque insuffisant pour finaliser le fichier. Libérez de l’espace puis relancez le transfert.']);
}
$written = 0;
$assemblyFailed = false;
$plainSample = '';
$fileCrypto = null;
$encryptedWriter = null;
try {
    if ($encryptionRequired) {
        $fileCrypto = CryptoManager::newDataKey('file:' . $storageName);
        $encryptedWriter = CryptoManager::createWriter($finalPath, $fileCrypto['dek'], $fileSize);
    } else {
        $finalFile = fopen($finalPath, 'xb');
        if ($finalFile === false) throw new RuntimeException('Impossible de créer le fichier final');
    }
    @chmod($finalPath, 0600);
} catch (Throwable $e) {
    error_log('CloudDrop upload final encryption setup failed: ' . $e->getMessage());
    upload_response(500, ['success' => false, 'error' => 'Impossible de préparer le stockage chiffré']);
}
for ($i = 0; $i < $totalChunks; $i++) {
    $chunkPath = $tempPrefix . $i;
    $chunkPayload = file_get_contents($chunkPath);
    if (!is_string($chunkPayload)) {
        $assemblyFailed = true;
        break;
    }
    $expectedLength = min(CHUNK_SIZE, $fileSize - ($i * CHUNK_SIZE));
    try {
        $plainChunk = $encryptionRequired
            ? CryptoManager::decryptTemporaryChunk($chunkPayload, (string)$temporaryDek, $uploadCryptoContext, $i, $expectedLength)
            : $chunkPayload;
        if (strlen($plainChunk) !== $expectedLength) throw new RuntimeException('Longueur de chunk invalide');
        if (strlen($plainSample) < 1048576) $plainSample .= substr($plainChunk, 0, 1048576 - strlen($plainSample));
        if ($encryptionRequired) {
            $encryptedWriter->write($plainChunk);
        } else {
            $chunkWritten = fwrite($finalFile, $plainChunk);
            if ($chunkWritten !== $expectedLength) throw new RuntimeException('Écriture finale incomplète');
        }
    } catch (Throwable $e) {
        error_log('CloudDrop upload assembly failed: ' . $e->getMessage());
        $assemblyFailed = true;
        break;
    }
    $written += $expectedLength;
}
try {
    $cryptoResult = $encryptionRequired ? $encryptedWriter->finish() : null;
    if (!$encryptionRequired) fclose($finalFile);
} catch (Throwable $e) {
    if ($encryptionRequired && $encryptedWriter instanceof EncryptedFileWriter) $encryptedWriter->abort();
    $assemblyFailed = true;
    $cryptoResult = null;
}
if ($assemblyFailed || $written !== $fileSize || !is_file($finalPath)) {
    @unlink($finalPath);
    upload_response(500, ['success' => false, 'error' => 'Assemblage du fichier incomplet']);
}
if (($encryptionRequired && !UploadPolicy::mimeAllowedContent($plainSample, $extension))
    || (!$encryptionRequired && !UploadPolicy::mimeAllowed($finalPath, $extension))) {
    @unlink($finalPath);
    foreach (glob($tempPrefix . '*') ?: [] as $chunkPath) if (is_file($chunkPath) && !is_link($chunkPath)) @unlink($chunkPath);
    @unlink($metaPath);
    upload_response(415, ['success' => false, 'error' => 'Le contenu du fichier ne correspond pas à son extension']);
}

try {
    $record = $fm->recordUpload($storageName, $userId, $written, $originalName, $folderId, $encryptionRequired ? [
        'wrapped_dek' => $fileCrypto['wrapped_dek'],
        'version' => 1,
        'block_size' => $cryptoResult['block_size'],
        'sha256' => $cryptoResult['sha256'],
    ] : []);
} catch (Throwable $e) {
    @unlink($finalPath);
    error_log('CloudDrop upload record failed: ' . $e->getMessage());
    upload_response(500, ['success' => false, 'error' => 'Enregistrement du fichier impossible']);
}
$response = [
    'success' => true,
    'complete' => true,
    'fileSize' => $written,
    'fileId' => $record['id'] ?? null,
];
file_put_contents($donePath, json_encode(['transfer' => $transferData, 'response' => $response], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
@chmod($donePath, 0600);
foreach (glob($tempPrefix . '*') ?: [] as $chunkPath) if (is_file($chunkPath) && !is_link($chunkPath)) @unlink($chunkPath);
@unlink($metaPath);
upload_response(200, $response);

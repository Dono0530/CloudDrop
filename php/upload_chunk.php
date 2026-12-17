<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/UploadPolicy.php';
require_once __DIR__ . '/../includes/UploadStorage.php';
require_once __DIR__ . '/../includes/CryptoManager.php';
require_once __DIR__ . '/../includes/UploadFinalizer.php';
require_once __DIR__ . '/../includes/UploadSchema.php';

function upload_chunk_response(int $status, array $payload): void
{
    JsonResponse::send($payload, $status);
}

if (!Auth::isLoggedIn()) upload_chunk_response(401, ['success' => false, 'error' => 'Connexion requise']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    upload_chunk_response(405, ['success' => false, 'error' => 'Méthode non autorisée']);
}
if (!Auth::validateCsrf((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    upload_chunk_response(403, ['success' => false, 'error' => 'Jeton de sécurité invalide. Rechargez la page.']);
}
if (!CryptoManager::isRequired()) {
    upload_chunk_response(503, ['success' => false, 'error' => 'Le chiffrement des fichiers doit être activé avant les nouveaux envois.']);
}
$chunkIndex = filter_var($_SERVER['HTTP_X_CHUNK_INDEX'] ?? null, FILTER_VALIDATE_INT);
$totalChunks = filter_var($_SERVER['HTTP_X_TOTAL_CHUNKS'] ?? null, FILTER_VALIDATE_INT);
$fileSize = filter_var($_SERVER['HTTP_X_FILE_SIZE'] ?? null, FILTER_VALIDATE_INT);
$folderId = filter_var($_SERVER['HTTP_X_FOLDER_ID'] ?? '0', FILTER_VALIDATE_INT);
$fileId = strtolower((string)($_SERVER['HTTP_X_FILE_ID'] ?? ''));
$originalName = rawurldecode((string)($_SERVER['HTTP_X_FILE_NAME'] ?? ''));
$clientHash = strtolower((string)($_SERVER['HTTP_X_CHUNK_SHA256'] ?? ''));
$nameInfo = UploadPolicy::validateName($originalName);
if (is_array($nameInfo)) $originalName = $nameInfo['name'];

if ($chunkIndex === false || $totalChunks === false || $fileSize === false || $folderId === false
    || !preg_match('/^[a-f0-9]{32,64}$/D', $fileId)
    || $originalName === '' || !preg_match('//u', $originalName) || strlen($originalName) > 255
    || !is_array($nameInfo) || !preg_match('/^[a-f0-9]{64}$/D', $clientHash)) {
    upload_chunk_response(400, ['success' => false, 'error' => 'Nom ou paramètres de fichier invalides']);
}
if ($fileSize < 1 || $fileSize > MAX_FILE_SIZE || $totalChunks < 1
    || $totalChunks !== (int)ceil($fileSize / CHUNK_SIZE)
    || $totalChunks > (int)ceil(MAX_FILE_SIZE / CHUNK_SIZE)
    || $chunkIndex < 0 || $chunkIndex >= $totalChunks || $folderId < 0) {
    upload_chunk_response(400, ['success' => false, 'error' => 'Taille ou découpage du fichier invalide']);
}
$expectedChunkSize = min(CHUNK_SIZE, $fileSize - ($chunkIndex * CHUNK_SIZE));
$contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
if ($contentLength !== false && $contentLength !== null && $contentLength !== $expectedChunkSize) {
    upload_chunk_response(400, ['success' => false, 'error' => 'Taille de morceau invalide']);
}

$userId = (int)$_SESSION['user_id'];
$v2Pilot = in_array($userId, UPLOAD_V2_USERS, true);
if ($v2Pilot && session_status() === PHP_SESSION_ACTIVE) session_write_close();
try {
    $fm = new FileManager();
    UploadSchema::assertReady();
} catch (Throwable $e) {
    error_log('CloudDrop upload schema unavailable: ' . $e->getMessage());
    $message = 'Base de données temporairement indisponible. Réessayez dans un instant.';
    upload_chunk_response(503, ['success' => false, 'error' => $message]);
}
if ($folderId > 0 && !$fm->canWriteFolder($folderId, $userId)) {
    upload_chunk_response(403, ['success' => false, 'error' => 'Dossier non autorisé']);
}

try {
    UploadStorage::ensureDirectories();
    $paths = UploadStorage::paths($userId, $fileId);
} catch (Throwable $e) {
    error_log('CloudDrop upload storage unavailable: ' . $e->getMessage());
    upload_chunk_response(503, ['success' => false, 'error' => 'Stockage sécurisé indisponible']);
}
if (is_link($paths['meta']) || is_link($paths['done']) || is_link($paths['cancel'])) {
    upload_chunk_response(500, ['success' => false, 'error' => 'Stockage temporaire invalide']);
}

$transferData = [
    'file_size' => $fileSize,
    'total_chunks' => $totalChunks,
    'folder_id' => $folderId,
    'original_name_hash' => hash('sha256', $originalName),
];
$uploadContext = 'upload:' . $userId . ':' . $fileId;
$userLock = UploadStorage::lock($paths['user_lock']);
if ($userLock === false) upload_chunk_response(503, ['success' => false, 'error' => 'Transfert temporairement indisponible']);
try {
    $uploadAccount = Database::getInstance()->fetchOne(
        'SELECT id FROM users WHERE id = ? AND (is_banned = 0 OR (banned_until IS NOT NULL AND banned_until <= NOW())) LIMIT 1',
        [$userId]
    );
} catch (Throwable) {
    flock($userLock, LOCK_UN);
    fclose($userLock);
    upload_chunk_response(503, ['success' => false, 'error' => 'Vérification du compte temporairement indisponible']);
}
if ($uploadAccount === null) {
    flock($userLock, LOCK_UN);
    fclose($userLock);
    upload_chunk_response(403, ['success' => false, 'error' => 'Ce compte ne peut plus envoyer de fichiers']);
}

$meta = null;
try {
    if (is_file($paths['done'])) {
        $done = UploadStorage::readJson($paths['done']);
        flock($userLock, LOCK_UN);
        fclose($userLock);
        if (is_array($done) && ($done['transfer'] ?? null) === $transferData && is_array($done['response'] ?? null)) {
            upload_chunk_response(200, $done['response']);
        }
        upload_chunk_response(409, ['success' => false, 'error' => 'Identifiant de transfert déjà utilisé']);
    }

    if (is_file($paths['cancel'])) {
        upload_chunk_response(410, ['success' => false, 'error' => 'Transfert supprimé']);
    }
    if (is_file($paths['meta'])) {
        $meta = UploadStorage::readJson($paths['meta']);
        $transferData = UploadStorage::matchLegacyName($meta, $originalName, $transferData);
        if (!is_array($meta) || ($meta['transfer'] ?? null) !== $transferData) {
            flock($userLock, LOCK_UN);
            fclose($userLock);
            upload_chunk_response(409, ['success' => false, 'error' => 'Les paramètres du transfert ont changé']);
        }
        $state = (string)($meta['state'] ?? '');
        if ($state === 'failed' || $state === 'cancelled' || is_file($paths['cancel'])) {
            flock($userLock, LOCK_UN);
            fclose($userLock);
            upload_chunk_response(410, ['success' => false, 'error' => (string)($meta['error'] ?? 'Transfert interrompu')]);
        }
        if ($state !== 'receiving') {
            flock($userLock, LOCK_UN);
            fclose($userLock);
            upload_chunk_response(200, ['success' => true, 'complete' => false, 'processing' => true, 'chunkIndex' => $chunkIndex]);
        }
    }

    $now = time();
    $age = $meta === null ? 0 : $now - max((int)$meta['updated_at'], (int)@filemtime($paths['meta']));
    if ($age >= UPLOAD_RESUME_TTL) {
        upload_chunk_response(410, ['success' => false, 'error' => 'La fenêtre de reprise de 10 minutes a expiré']);
    }
    if ($meta === null || $age >= UploadStorage::RECEIVING_IDLE_SECONDS) {
        if (!UploadStorage::hasFreeTransferSlot($userId, $paths['meta'], $now)) {
            upload_chunk_response(429, ['success' => false, 'error' => 'Tous les transferts sont occupés. Réessayez après la fin d’un envoi ou deux minutes d’inactivité.']);
        }
    }

    if ($meta !== null && $age >= UploadStorage::RECEIVING_IDLE_SECONDS) {
        // Réserver la place avant de relâcher le verrou utilisateur, sans recréer un fichier supprimé.
        $transferLock = UploadStorage::lock($paths['lock'], true);
        if ($transferLock === false) upload_chunk_response(503, ['success' => false, 'error' => 'Reprise temporairement occupée']);
        try {
            $meta = UploadStorage::readJson($paths['meta']);
            if (($meta['state'] ?? '') !== 'receiving' || is_file($paths['cancel'])) {
                upload_chunk_response(409, ['success' => false, 'error' => 'État du transfert modifié']);
            }
            $meta['updated_at'] = $now;
            UploadStorage::writeJson($paths['meta'], $meta);
        } finally {
            flock($transferLock, LOCK_UN);
            fclose($transferLock);
        }
    }

    if ($meta === null) {
        $diskLocks = DatabaseAdvisoryLock::acquire(['upload:global-disk-reservation']);
        if ($diskLocks === null) {
            flock($userLock, LOCK_UN);
            fclose($userLock);
            upload_chunk_response(503, ['success' => false, 'error' => 'Réservation de stockage temporairement occupée. Réessayez.']);
        }

        try {
            $now = time();
            $activeMetaPaths = glob(rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.meta');
            if ($activeMetaPaths === false) throw new RuntimeException('Impossible d’inspecter les réservations d’upload.');
            $reservedBytes = 0;
            $globalTemporaryReserved = 0;
            $globalFinalReserved = 0;
            $reservedStates = ['receiving', 'queued', 'assembling', 'encrypting', 'retry_wait', 'failed'];

            foreach ($activeMetaPaths as $activeMetaPath) {
                if (!is_file($activeMetaPath) || is_link($activeMetaPath)
                    || !preg_match('/^(\d{1,10})_([a-f0-9]{32,64})\.meta$/D', basename($activeMetaPath), $metaMatch)) {
                    continue;
                }
                $fileModifiedAt = @filemtime($activeMetaPath);
                if ($fileModifiedAt === false || $now - $fileModifiedAt >= UPLOAD_RESUME_TTL) continue;
                $activeMeta = UploadStorage::readJson($activeMetaPath);
                if (!is_array($activeMeta)) throw new RuntimeException('Métadonnées de réservation illisibles.');
                $lastActivity = max((int)($activeMeta['updated_at'] ?? 0), $fileModifiedAt);
                if ($now - $lastActivity >= UPLOAD_RESUME_TTL) continue;
                $activeState = (string)($activeMeta['state'] ?? 'receiving');
                if (!in_array($activeState, $reservedStates, true)) continue;

                $activeUserId = (int)$metaMatch[1];
                $activePaths = UploadStorage::paths($activeUserId, $metaMatch[2]);
                if (is_file($activePaths['cancel'])) continue;

                $activeTransfer = $activeMeta['transfer'] ?? null;
                if (!is_array($activeTransfer)) throw new RuntimeException('Réservation d’upload incomplète.');
                $reservedSize = filter_var($activeTransfer['file_size'] ?? null, FILTER_VALIDATE_INT);
                $reservedChunks = filter_var($activeTransfer['total_chunks'] ?? null, FILTER_VALIDATE_INT);
                if ($reservedSize === false || $reservedChunks === false) throw new RuntimeException('Valeurs de réservation invalides.');
                try {
                    $budget = UploadStorage::reservationBudget((int)$reservedSize, (int)$reservedChunks);
                } catch (InvalidArgumentException) {
                    throw new RuntimeException('Réservation de taille invalide.');
                }

                $globalTemporaryReserved += $budget['temporary'];
                $globalFinalReserved += $budget['final'];
                if ($activeUserId === $userId) {
                    $reservedBytes += (int)$reservedSize;
                }
            }

            $usedBytes = $fm->getUserStorageUsage($userId);
            $storageQuota = $fm->getUserStorageQuota($userId);
            if ($usedBytes + $reservedBytes + $fileSize > $storageQuota) {
                DatabaseAdvisoryLock::release($diskLocks);
                $diskLocks = null;
                flock($userLock, LOCK_UN);
                fclose($userLock);
                upload_chunk_response(413, [
                    'success' => false,
                    'error' => 'Quota de stockage atteint (' . FileManager::formatBytes($storageQuota) . '). Supprimez des fichiers avant d’en envoyer d’autres.',
                ]);
            }

            $newBudget = UploadStorage::reservationBudget((int)$fileSize, (int)$totalChunks);
            $tempFree = @disk_free_space(TEMP_DIR);
            $finalFree = @disk_free_space(UPLOAD_DIR);
            $minimumFree = max(0, (int)UPLOAD_MIN_FREE_BYTES);
            $tempStat = @stat(TEMP_DIR);
            $finalStat = @stat(UPLOAD_DIR);
            $sameVolume = !is_array($tempStat) || !is_array($finalStat)
                || (int)($tempStat['dev'] ?? -1) === (int)($finalStat['dev'] ?? -2);

            $insufficientSpace = $tempFree === false || $finalFree === false;
            if (!$insufficientSpace && $sameVolume) {
                $required = $globalTemporaryReserved + $globalFinalReserved
                    + $newBudget['temporary'] + $newBudget['final'] + $minimumFree;
                $insufficientSpace = min($tempFree, $finalFree) < $required;
            } elseif (!$insufficientSpace) {
                $insufficientSpace = $tempFree < $globalTemporaryReserved + $newBudget['temporary'] + $minimumFree
                    || $finalFree < $globalFinalReserved + $newBudget['final'] + $minimumFree;
            }
            if ($insufficientSpace) {
                DatabaseAdvisoryLock::release($diskLocks);
                $diskLocks = null;
                flock($userLock, LOCK_UN);
                fclose($userLock);
                upload_chunk_response(507, [
                    'success' => false,
                    'error' => 'Espace disque insuffisant pour les morceaux chiffrés et la finalisation. Libérez de l’espace puis réessayez.',
                ]);
            }

            $temporaryKey = CryptoManager::newDataKey($uploadContext);
            $meta = [
                'name_encoding' => 'utf8',
                'created_at' => $now,
                'protocol' => $v2Pilot ? 2 : 1,
                'chunk_size' => CHUNK_SIZE,
                'updated_at' => $now,
                'state' => 'receiving',
                'progress_chunks' => 0,
                'transfer' => $transferData,
                'extension' => $nameInfo['extension'],
                'encrypted_original_name' => CryptoManager::encryptName($originalName, $uploadContext),
                'crypto' => ['wrapped_dek' => $temporaryKey['wrapped_dek'], 'version' => 2],
            ];
            UploadStorage::writeJson($paths['meta'], $meta);
        } finally {
            DatabaseAdvisoryLock::release($diskLocks);
        }
    }
} catch (Throwable $e) {
    flock($userLock, LOCK_UN);
    fclose($userLock);
    error_log('CloudDrop upload reservation failed: ' . $e->getMessage());
    upload_chunk_response(500, ['success' => false, 'error' => 'Impossible de réserver ce transfert']);
}
flock($userLock, LOCK_UN);
fclose($userLock);

if (!is_array($meta) || is_file($paths['cancel'])) {
    upload_chunk_response(410, ['success' => false, 'error' => 'Transfert annulé ou expiré']);
}
if (time() - (int)($meta['updated_at'] ?? 0) >= UPLOAD_RESUME_TTL) {
    upload_chunk_response(410, ['success' => false, 'error' => 'La fenêtre de reprise de 10 minutes a expiré']);
}
$wrappedTemporaryKey = $meta['crypto']['wrapped_dek'] ?? null;
if (!is_string($wrappedTemporaryKey) || $wrappedTemporaryKey === '') {
    upload_chunk_response(500, ['success' => false, 'error' => 'Métadonnées de chiffrement invalides']);
}

$chunkPath = $paths['prefix'] . $chunkIndex;
$digestPath = $chunkPath . '.sha256';
$userSlot = false;
for ($slot = 0; $slot < (UPLOAD_CONCURRENT_LIMIT * UPLOAD_CHUNK_CONCURRENCY); $slot++) {
    $userSlot = UploadStorage::lock(UploadStorage::userChunkSlotLockPath($userId, $slot), true);
    if ($userSlot !== false) break;
}
if ($userSlot === false) {
    header('Retry-After: 1');
    upload_chunk_response(429, ['success' => false, 'error' => 'Trop de morceaux sont déjà en cours pour ce compte. Réessayez dans un instant.']);
}
$transferSlot = false;
for ($slot = 0; $slot < UPLOAD_CHUNK_CONCURRENCY; $slot++) {
    $transferSlot = UploadStorage::lock(UploadStorage::transferChunkSlotLockPath($userId, $fileId, $slot), true);
    if ($transferSlot !== false) break;
}
if ($transferSlot === false) {
    flock($userSlot, LOCK_UN);
    fclose($userSlot);
    header('Retry-After: 1');
    upload_chunk_response(429, ['success' => false, 'error' => 'Trop de morceaux sont déjà en cours pour ce fichier. Réessayez dans un instant.']);
}
clearstatcache();
if (!is_file($paths['meta']) || is_file($paths['cancel'])) {
    upload_chunk_response(410, ['success' => false, 'error' => 'Transfert supprimé ou expiré']);
}
$chunkLock = UploadStorage::lock(UploadStorage::chunkLockPath($userId, $fileId, $chunkIndex), true);
if ($chunkLock === false) {
    header('Retry-After: 1');
    upload_chunk_response(429, ['success' => false, 'error' => 'Ce morceau est déjà en cours. Réessayez dans un instant.']);
}
if (is_link($chunkPath) || is_link($digestPath)) {
    flock($chunkLock, LOCK_UN);
    fclose($chunkLock);
    upload_chunk_response(500, ['success' => false, 'error' => 'Morceau temporaire invalide']);
}

$useCursor = ($meta['protocol'] ?? 1) === 2;
$existing = $useCursor ? UploadStorage::chunkDigest($chunkPath) : null;
if ($useCursor && ($meta['chunk_size'] ?? CHUNK_SIZE) !== CHUNK_SIZE) {
    upload_chunk_response(409, ['success' => false, 'error' => 'Découpage du transfert incompatible.']);
}
if ($existing !== null && !hash_equals($existing, $clientHash)) {
    upload_chunk_response(409, ['success' => false, 'error' => 'Ce morceau a déjà été confirmé avec un contenu différent.']);
}
if ($existing !== null) {
    $stream = fopen('php://input', 'rb');
    $hash = hash_init('sha256');
    $bytes = hash_update_stream($hash, $stream, $expectedChunkSize + 1);
    fclose($stream);
    if ($bytes !== $expectedChunkSize || !hash_equals($existing, hash_final($hash))) {
        upload_chunk_response(422, ['success' => false, 'error' => 'Le contenu reçu diffère du morceau confirmé.']);
    }
}
// A retry after a lost acknowledgment must still reconcile the transfer state.
if ($existing === null) {
    $partPath = $chunkPath . '.' . bin2hex(random_bytes(8)) . '.part';
    @touch($paths['meta']);
    $input = @fopen('php://input', 'rb');
    $output = @fopen($partPath, 'xb');
    if ($input === false || $output === false) {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) fclose($output);
        @unlink($partPath);
        flock($chunkLock, LOCK_UN);
        fclose($chunkLock);
        upload_chunk_response(500, ['success' => false, 'error' => 'Impossible de préparer le morceau']);
    }
    @chmod($partPath, 0600);
    $sample = '';
    try {
        $temporaryDek = CryptoManager::unwrapDataKey($wrappedTemporaryKey, $uploadContext);
        $serverHash = CryptoManager::encryptTemporaryChunkStream(
            $input,
            $output,
            $temporaryDek,
            $uploadContext,
            (int)$chunkIndex,
            $expectedChunkSize,
            65536,
            $sample
        );
        if (!fflush($output)) throw new RuntimeException('Écriture du morceau incomplète.');
        if (function_exists('fsync') && !@fsync($output)) throw new RuntimeException('Synchronisation du morceau impossible.');
    } catch (Throwable $e) {
        fclose($input);
        fclose($output);
        @unlink($partPath);
        flock($chunkLock, LOCK_UN);
        fclose($chunkLock);
        error_log('CloudDrop temporary chunk write failed: ' . $e->getMessage());
        upload_chunk_response(500, ['success' => false, 'error' => 'Écriture temporaire impossible. Réessayez cet envoi.']);
    }
    fclose($input);
    fclose($output);
    if (!hash_equals($clientHash, $serverHash)) {
        @unlink($partPath);
        flock($chunkLock, LOCK_UN);
        fclose($chunkLock);
        upload_chunk_response(422, ['success' => false, 'error' => 'Le hash du morceau ne correspond pas. Réessayez cet envoi.']);
    }
    $digestTemp = $digestPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
    $digestFile = @fopen($digestTemp, 'xb');
    // The encrypted payload was fsynced above. A lost sidecar makes the
    // index missing on resume, never a successful confirmation of bad data.
    $saved = $digestFile && fwrite($digestFile, $serverHash) === 64 && fflush($digestFile);
    if ($digestFile) fclose($digestFile);
    if (!$saved) {
        @unlink($partPath);
        @unlink($digestTemp);
        flock($chunkLock, LOCK_UN);
        fclose($chunkLock);
        upload_chunk_response(500, ['success' => false, 'error' => 'Impossible d’enregistrer le contrôle d’intégrité']);
    }
    @chmod($digestTemp, 0600);
    if ((is_file($digestPath) && !@unlink($digestPath)) || (is_file($chunkPath) && !@unlink($chunkPath))) {
        @unlink($partPath);
        @unlink($digestTemp);
        flock($chunkLock, LOCK_UN);
        fclose($chunkLock);
        upload_chunk_response(500, ['success' => false, 'error' => 'Impossible de remplacer un morceau repris']);
    }
    if (!@rename($partPath, $chunkPath)) {
        @unlink($partPath);
        @unlink($digestTemp);
        flock($chunkLock, LOCK_UN);
        fclose($chunkLock);
        upload_chunk_response(500, ['success' => false, 'error' => 'Erreur de sauvegarde du morceau']);
    }
    if (!@rename($digestTemp, $digestPath)) {
        @unlink($digestTemp);
        @unlink($chunkPath);
        flock($chunkLock, LOCK_UN);
        fclose($chunkLock);
        upload_chunk_response(500, ['success' => false, 'error' => 'Erreur de sauvegarde du contrôle d’intégrité']);
    }
    @chmod($chunkPath, 0600);
}
flock($chunkLock, LOCK_UN);
fclose($chunkLock);

$transferLock = UploadStorage::lock($paths['lock'], true);
if ($transferLock === false) upload_chunk_response(503, ['success' => false, 'error' => 'Transfert temporairement indisponible']);
$meta = UploadStorage::readJson($paths['meta']);
if (!is_array($meta) && is_file($paths['done'])) {
    $done = UploadStorage::readJson($paths['done']);
    if (($done['transfer'] ?? null) === $transferData && is_array($done['response'] ?? null)) {
        upload_chunk_response(200, $done['response']);
    }
}
if (!is_array($meta) || ($meta['state'] ?? '') === 'cancelled' || is_file($paths['cancel'])) {
    if (($meta['state'] ?? '') === 'cancelled' || is_file($paths['cancel'])) {
        @unlink($chunkPath);
        @unlink($digestPath);
    }
    flock($transferLock, LOCK_UN);
    fclose($transferLock);
    upload_chunk_response(410, ['success' => false, 'error' => 'Transfert annulé ou expiré']);
}
if (($meta['state'] ?? '') === 'failed') {
    flock($transferLock, LOCK_UN);
    fclose($transferLock);
    upload_chunk_response(200, ['success' => true, 'complete' => false, 'processing' => true, 'chunkIndex' => $chunkIndex]);
}
if (($meta['state'] ?? '') !== 'receiving') {
    flock($transferLock, LOCK_UN);
    fclose($transferLock);
    upload_chunk_response(200, ['success' => true, 'complete' => false, 'processing' => true, 'chunkIndex' => $chunkIndex]);
}
$meta['updated_at'] = time();
if ($useCursor) {
    $allChunksPresent = UploadStorage::advanceCursor($meta, $paths['prefix'], $totalChunks);
} else {
    $allChunksPresent = true;
    for ($index = 0; $index < $totalChunks; $index++) {
        if (UploadStorage::chunkDigest($paths['prefix'] . $index) === null) {
            $allChunksPresent = false;
            break;
        }
    }
}
if (!$allChunksPresent) UploadStorage::writeJson($paths['meta'], $meta);
if ($allChunksPresent) {
    $meta['state'] = 'queued';
    $meta['phase'] = 'queued';
    $meta['updated_at'] = time();
    $meta['progress_chunks'] = 0;
    $meta['progress_percent'] = 90;
    UploadStorage::writeJson($paths['meta'], $meta);
    $processing = true;
} else {
    $processing = false;
}
flock($transferLock, LOCK_UN);
fclose($transferLock);

if ($processing) {
    try {
        UploadFinalizer::dispatch($userId, $fileId, $fileSize);
    } catch (Throwable $e) {
        UploadFinalizer::defer($userId, $fileId, $e->getMessage());
    }
}

upload_chunk_response(200, [
    'success' => true,
    'complete' => false,
    'processing' => $processing,
    'chunkIndex' => (int)$chunkIndex,
]);

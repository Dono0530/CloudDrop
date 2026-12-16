<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !(defined('CLOUDDROP_INTERNAL_FINALIZER') && CLOUDDROP_INTERNAL_FINALIZER === true)) {
    http_response_code(404);
    exit;
}

if (PHP_SAPI === 'cli' && !defined('CLOUDDROP_INTERNAL_FINALIZER')) {
    define('CLOUDDROP_INTERNAL_FINALIZER', true);
}

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../includes/FileManager.php';
require_once __DIR__ . '/../../includes/UploadPolicy.php';
require_once __DIR__ . '/../../includes/UploadStorage.php';
require_once __DIR__ . '/../../includes/CryptoManager.php';
require_once __DIR__ . '/../../includes/UploadFinalizer.php';
require_once __DIR__ . '/../../includes/UploadSchema.php';
require_once __DIR__ . '/../../includes/UploadAssembler.php';

set_time_limit(0);
ignore_user_abort(true);

try {
    UploadStorage::ensureDirectories();
} catch (Throwable $e) {
    if (PHP_SAPI === 'cli') fwrite(STDERR, 'Stockage indisponible : ' . $e->getMessage() . PHP_EOL);
    UploadFinalizer::log(0, 'system', 'Stockage indisponible : ' . $e->getMessage());
    if (PHP_SAPI === 'cli') exit(1);
    throw $e;
}
if (!CryptoManager::isRequired()) {
    $message = 'Le chiffrement est requis pour finaliser les uploads.';
    if (PHP_SAPI === 'cli') fwrite(STDERR, $message . PHP_EOL);
    UploadFinalizer::log(0, 'system', $message);
    if (PHP_SAPI === 'cli') exit(1);
    throw new RuntimeException($message);
}

$tempDirectory = rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$targetUserId = null;
$targetFileId = null;
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--transfer') {
    $targetUserId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
    $targetFileId = strtolower((string)($argv[3] ?? ''));
    if ($targetUserId === false || $targetUserId < 1 || !preg_match('/^[a-f0-9]{32,64}$/D', $targetFileId)) {
        fwrite(STDERR, "Arguments de transfert invalides.\n");
        exit(2);
    }
} elseif (defined('CLOUDDROP_FINALIZER_TRANSFER') && is_array(CLOUDDROP_FINALIZER_TRANSFER)) {
    $targetUserId = (int)(CLOUDDROP_FINALIZER_TRANSFER['user_id'] ?? 0);
    $targetFileId = strtolower((string)(CLOUDDROP_FINALIZER_TRANSFER['file_id'] ?? ''));
    if ($targetUserId < 1 || !preg_match('/^[a-f0-9]{32,64}$/D', $targetFileId)) {
        throw new RuntimeException('Identifiant de transfert invalide pour la finalisation.');
    }
}

$entries = scandir($tempDirectory);
if (!is_array($entries)) {
    $message = "Impossible de lire la file de finalisation.";
    if (PHP_SAPI === 'cli') fwrite(STDERR, $message . PHP_EOL);
    if ($targetUserId && $targetFileId) UploadFinalizer::defer($targetUserId, $targetFileId, $message);
    if (PHP_SAPI === 'cli') exit(1);
    throw new RuntimeException($message);
}

$processed = 0;
foreach ($entries as $entry) {
    if (!preg_match('/^(\d{1,10})_([a-f0-9]{32,64})\.meta$/D', $entry, $matches)) continue;
    $userId = (int)$matches[1];
    $fileId = $matches[2];
    if ($targetUserId !== null && ($userId !== $targetUserId || $fileId !== $targetFileId)) continue;
    $paths = UploadStorage::paths($userId, $fileId);
    $meta = UploadStorage::readJson($paths['meta']);
    if (!is_array($meta)) continue;
    $candidateState = (string)($meta['state'] ?? '');
    if ($candidateState === 'failed' && UploadFinalizer::recoverFailed($userId, $fileId)) {
        $meta = UploadStorage::readJson($paths['meta']) ?? $meta;
        $candidateState = (string)($meta['state'] ?? '');
    }
    if ($candidateState === 'retry_wait' && (int)($meta['retry_after'] ?? 0) > time()) continue;
    if (!in_array($candidateState, ['queued', 'assembling', 'encrypting', 'retry_wait'], true)) continue;
    $transferLock = UploadStorage::lock($paths['lock'], true);
    if ($transferLock === false) continue;

    $fileManager = null;
    try {
        if (!UploadFinalizer::canProcessUser($userId)) continue;
        $meta = UploadStorage::readJson($paths['meta']);
        if (!is_array($meta)) continue;
        $state = (string)($meta['state'] ?? '');
        if ($state === 'retry_wait') {
            if ((int)($meta['retry_after'] ?? 0) > time()) continue;
            $state = (string)($meta['retry_state'] ?? 'queued');
        }
        if (!in_array($state, ['queued', 'assembling', 'encrypting'], true)) continue;
        $meta['state'] = $state;
        $meta['phase'] = $state;
        $meta['attempt_count'] = max(0, (int)($meta['attempt_count'] ?? 0)) + 1;
        $meta['last_attempt_at'] = time();
        unset($meta['retry_after'], $meta['worker_started_at']);
        UploadStorage::writeJson($paths['meta'], $meta);
        $fileManager = new FileManager();
        CryptoManager::assertReady();
        if (is_file($paths['cancel'])) {
            @unlink($paths['assembled']);
            @unlink($paths['assembled_part']);
            UploadStorage::removeTransferFiles($paths['prefix']);
            $meta['state'] = 'cancelled';
            $meta['phase'] = 'cancelled';
            $meta['error'] = 'Transfert annulé';
            $meta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $meta);
            continue;
        }

        $transfer = $meta['transfer'] ?? null;
        $fileSize = filter_var(is_array($transfer) ? ($transfer['file_size'] ?? null) : null, FILTER_VALIDATE_INT);
        $totalChunks = filter_var(is_array($transfer) ? ($transfer['total_chunks'] ?? null) : null, FILTER_VALIDATE_INT);
        $folderId = filter_var(is_array($transfer) ? ($transfer['folder_id'] ?? null) : null, FILTER_VALIDATE_INT);
        $extension = strtolower((string)($meta['extension'] ?? ''));
        UploadSchema::assertReady();
        if ($fileSize === false || $totalChunks === false || $folderId === false || $fileSize < 1 || $fileSize > MAX_FILE_SIZE || $folderId < 0
            || $totalChunks < 1 || $totalChunks !== (int)ceil($fileSize / CHUNK_SIZE)) {
            throw new RuntimeException('Paramètres de transfert invalides.');
        }
        if ($folderId > 0 && !$fileManager->canWriteFolder((int)$folderId, $userId)) {
            throw new RuntimeException('Les droits sur le dossier ont changé pendant le transfert.');
        }

        $wrappedTemporaryKey = $meta['crypto']['wrapped_dek'] ?? null;
        $encryptedName = $meta['encrypted_original_name'] ?? null;
        if (!is_string($wrappedTemporaryKey) || !is_string($encryptedName)) throw new RuntimeException('Métadonnées chiffrées invalides.');
        $uploadContext = 'upload:' . $userId . ':' . $fileId;
        $temporaryDek = CryptoManager::unwrapDataKey($wrappedTemporaryKey, $uploadContext);
        $originalName = CryptoManager::decryptName($encryptedName, $uploadContext);
        $nameInfo = UploadPolicy::validateName($originalName);
        if (!is_array($nameInfo)) throw new RuntimeException('Nom de fichier invalide.');
        $originalName = $nameInfo['name'];
        $extension = $nameInfo['extension'];

        $storageName = (string)($meta['storage_name'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}(?:\.[a-z0-9]{1,20})?$/D', $storageName)) {
            $storageName = bin2hex(random_bytes(32));
            $meta['storage_name'] = $storageName;
        }
        $alreadyRecorded = $fileManager->getFileByFilename($storageName);
        if (is_array($alreadyRecorded) && (int)($alreadyRecorded['user_id'] ?? 0) === $userId) {
            $response = ['success' => true, 'complete' => true, 'fileSize' => (int)$fileSize, 'fileId' => (int)$alreadyRecorded['id']];
            UploadStorage::writeJson($paths['done'], ['transfer' => $transfer, 'response' => $response]);
            UploadStorage::removeTransferFiles($paths['prefix']);
            @unlink($paths['assembled']);
            @unlink($paths['meta']);
            $processed++;
            continue;
        }

        $uploadDirectory = realpath(UPLOAD_DIR);
        if ($uploadDirectory === false) throw new RuntimeException('Stockage final inaccessible.');
        $finalPath = $uploadDirectory . DIRECTORY_SEPARATOR . $storageName;
        $finalPart = $uploadDirectory . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part';
        if (is_link($finalPath) || is_link($finalPart)) throw new RuntimeException('Chemin final invalide.');

        $fileCryptoMeta = $meta['file_crypto'] ?? null;
        if (!is_array($fileCryptoMeta) || !is_string($fileCryptoMeta['wrapped_dek'] ?? null)) {
            $fileCrypto = CryptoManager::newDataKey('file:' . $storageName);
            $fileCryptoMeta = ['wrapped_dek' => $fileCrypto['wrapped_dek'], 'version' => 1, 'block_size' => ENCRYPTION_BLOCK_SIZE];
            $meta['file_crypto'] = $fileCryptoMeta;
            $meta['storage_name'] = $storageName;
            UploadStorage::writeJson($paths['meta'], $meta);
        } else {
            $fileCrypto = [
                'wrapped_dek' => $fileCryptoMeta['wrapped_dek'],
                'dek' => CryptoManager::unwrapDataKey((string)$fileCryptoMeta['wrapped_dek'], 'file:' . $storageName),
            ];
        }

        $phase = (string)($meta['phase'] ?? '');
        $mimeType = (string)($meta['mime_type'] ?? 'application/octet-stream');
        $riskLevel = in_array(($meta['risk_level'] ?? ''), ['normal', 'elevated'], true)
            ? (string)$meta['risk_level'] : 'normal';
        $plainHash = (string)($meta['sha256'] ?? $meta['plain_sha256'] ?? '');
        if ($phase === 'publish' && preg_match('/^[a-f0-9]{64}$/D', $plainHash)) {
            $candidatePath = is_file($finalPart) ? $finalPart : $finalPath;
            if (!is_file($candidatePath) || is_link($candidatePath)
                || CryptoManager::plainSize($candidatePath) !== (int)$fileSize
                || !CryptoManager::verifyEncryptedFile($candidatePath, (string)$fileCryptoMeta['wrapped_dek'], 'file:' . $storageName, $plainHash)) {
                throw new RuntimeException('Le fichier temporaire chiffré est invalide.');
            }
            $cryptoResult = [
                'plain_size' => (int)$fileSize,
                'sha256' => $plainHash,
                'block_size' => (int)($fileCryptoMeta['block_size'] ?? ENCRYPTION_BLOCK_SIZE),
            ];
        } else {
            if (is_file($finalPath) && !@unlink($finalPath)) throw new RuntimeException('Chemin final invalide.');
            @unlink($finalPart);
            $meta['state'] = 'assembling';
            $meta['phase'] = 'assembling';
            $meta['progress_chunks'] = 0;
            $meta['progress_percent'] = 90;
            $meta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $meta);
            $cryptoResult = UploadAssembler::encryptChunks(
                $paths,
                $finalPart,
                $temporaryDek,
                (string)$fileCrypto['dek'],
                $uploadContext,
                $originalName,
                (int)$fileSize,
                (int)$totalChunks,
                $paths['cancel'],
                static function (int $done, int $total) use (&$meta, $paths): void {
                    $meta['progress_chunks'] = $done;
                    $meta['progress_percent'] = 90 + (9 * ($done / max(1, $total)));
                    $meta['phase'] = 'assembling';
                    $meta['updated_at'] = time();
                    UploadStorage::writeJson($paths['meta'], $meta);
                }
            );
            @chmod($finalPart, 0600);
            $mimeType = $cryptoResult['mime_type'];
            $riskLevel = $cryptoResult['risk_level'];
            $plainHash = $cryptoResult['sha256'];
            $meta['mime_type'] = $mimeType;
            $meta['risk_level'] = $riskLevel;
            $meta['plain_sha256'] = $plainHash;
            $meta['sha256'] = $plainHash;
            $meta['encrypted_block_size'] = $cryptoResult['block_size'];
            $meta['state'] = 'encrypting';
            $meta['phase'] = 'publish';
            $meta['progress_percent'] = 99;
            $meta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $meta);
        }

        if (is_file($paths['cancel'])) throw new RuntimeException('__UPLOAD_CANCELLED__');
        if ($folderId > 0 && !$fileManager->canWriteFolder((int)$folderId, $userId)) {
            throw new RuntimeException('Les droits sur le dossier ont changé pendant le transfert.');
        }
        if (!is_file($finalPath)) {
            if (!is_file($finalPart) || !@rename($finalPart, $finalPath)) {
                throw new RuntimeException('Publication atomique du fichier impossible.');
            }
        }

        $cryptoData = [
            'wrapped_dek' => $fileCryptoMeta['wrapped_dek'],
            'version' => 1,
            'block_size' => (int)$cryptoResult['block_size'],
            'sha256' => $plainHash,
        ];
        try {
            $record = $fileManager->recordUpload($storageName, $userId, (int)$fileSize, $originalName, (int)$folderId, $cryptoData, $mimeType, $riskLevel, $extension);
        } catch (Throwable $e) {
            $record = $fileManager->getFileByFilename($storageName) ?? [];
            if ((int)($record['user_id'] ?? 0) !== $userId) {
                throw $e;
            }
        }
        $response = ['success' => true, 'complete' => true, 'fileSize' => (int)$fileSize, 'fileId' => (int)($record['id'] ?? 0)];
        UploadStorage::writeJson($paths['done'], ['transfer' => $transfer, 'response' => $response]);
        UploadFinalizer::log($userId, $fileId, 'Transfert finalisé avec succès.');
        @unlink($paths['assembled']);
        @unlink($paths['assembled_part']);
        UploadStorage::removeTransferFiles($paths['prefix']);
        @unlink($paths['meta']);
        $processed++;
    } catch (Throwable $e) {
        $meta = UploadStorage::readJson($paths['meta']) ?? [];
        $state = (string)($meta['state'] ?? $state ?? 'queued');
        $knownStorageName = (string)($meta['storage_name'] ?? '');
        if ($fileManager instanceof FileManager && $knownStorageName !== '' && preg_match('/^[a-f0-9]{64}(?:\.[a-z0-9]{1,20})?$/D', $knownStorageName)) {
            try {
                $knownRecord = $fileManager->getFileByFilename($knownStorageName);
                if (is_array($knownRecord) && (int)($knownRecord['user_id'] ?? 0) === $userId) {
                    $response = [
                        'success' => true,
                        'complete' => true,
                        'fileSize' => (int)($meta['transfer']['file_size'] ?? 0),
                        'fileId' => (int)$knownRecord['id'],
                    ];
                    UploadStorage::writeJson($paths['done'], ['transfer' => $meta['transfer'] ?? [], 'response' => $response]);
                    @unlink($paths['assembled']);
                    UploadStorage::removeTransferFiles($paths['prefix']);
                    @unlink($paths['meta']);
                    UploadFinalizer::log($userId, $fileId, 'Enregistrement déjà présent après une réponse SQL interrompue.');
                    $processed++;
                    continue;
                }
            } catch (Throwable $recoveryError) {
                UploadFinalizer::log($userId, $fileId, 'Réconciliation SQL reportée : ' . $recoveryError->getMessage());
            }
        }
        if ($e->getMessage() === '__UPLOAD_CANCELLED__') {
            @unlink($paths['assembled']);
            @unlink($paths['assembled_part']);
            UploadStorage::removeTransferFiles($paths['prefix']);
            @unlink($paths['meta']);
            @unlink($paths['cancel']);
            UploadFinalizer::log($userId, $fileId, 'Transfert annulé par le propriétaire.');
        } else {
            $message = $e->getMessage();
            @unlink($paths['assembled']);
            @unlink($paths['assembled_part']);
            unset($meta['worker_started_at']);
            $attempts = max(1, (int)($meta['attempt_count'] ?? 1));
            $age = time() - (int)($meta['created_at'] ?? time());
            $permanent = UploadFinalizer::isPermanentFailure($message);
            $exhausted = $attempts >= UPLOAD_FINALIZE_MAX_ATTEMPTS || $age >= UPLOAD_RESUME_TTL;
            UploadFinalizer::log($userId, $fileId, 'Finalisation échouée (' . ($permanent ? 'définitive' : 'temporaire') . ', tentative ' . $attempts . '): ' . $message);
            if ($permanent || $exhausted) {
                if (($meta['phase'] ?? '') !== 'publish') {
                    @unlink(rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part');
                }
                $meta['state'] = 'failed';
                $meta['phase'] = 'failed';
                $meta['error'] = UploadFinalizer::userMessage($message);
                $meta['last_error'] = substr($message, 0, 1000);
            } else {
                if (($meta['phase'] ?? '') !== 'publish') {
                    @unlink(rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part');
                }
                $retryState = in_array($state, ['queued', 'assembling', 'encrypting'], true) ? $state : 'queued';
                $meta['state'] = 'retry_wait';
                $meta['phase'] = 'retry_wait';
                $meta['retry_state'] = $retryState;
                $meta['retry_after'] = time() + UploadFinalizer::retryDelay($attempts);
                $meta['error'] = UploadFinalizer::userMessage($message);
                $meta['last_error'] = substr($message, 0, 1000);
            }
        }
        if ($e->getMessage() !== '__UPLOAD_CANCELLED__') {
            $meta['updated_at'] = time();
            try {
                UploadStorage::writeJson($paths['meta'], $meta);
            } catch (Throwable $writeError) {
                UploadFinalizer::log($userId, $fileId, 'Écriture de l’état échouée : ' . $writeError->getMessage());
            }
        }
    } finally {
        flock($transferLock, LOCK_UN);
        fclose($transferLock);
    }
}

if (PHP_SAPI === 'cli') fwrite(STDOUT, "Transferts finalisés : {$processed}.\n");

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !(defined('CLOUDDROP_INTERNAL_FINALIZER') && CLOUDDROP_INTERNAL_FINALIZER === true)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../includes/FileManager.php';
require_once __DIR__ . '/../../includes/UploadPolicy.php';
require_once __DIR__ . '/../../includes/UploadStorage.php';
require_once __DIR__ . '/../../includes/CryptoManager.php';
require_once __DIR__ . '/../../includes/UploadFinalizer.php';
require_once __DIR__ . '/../../includes/UploadSchema.php';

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
if (!CryptoManager::isRequired() || !class_exists('finfo')) {
    $message = "Le chiffrement et l'extension Fileinfo sont requis pour finaliser les uploads.";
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
            || $totalChunks < 1 || $totalChunks !== (int)ceil($fileSize / CHUNK_SIZE)
            || !UploadPolicy::extensionAllowed($extension)) {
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
        if (!is_array(UploadPolicy::validateName($originalName))) throw new RuntimeException('Nom de fichier invalide.');

        $assembledPath = $paths['assembled'];
        if ($state !== 'encrypting') {
            $meta['state'] = 'assembling';
            $meta['phase'] = 'assembling';
            $meta['progress_chunks'] = 0;
            $meta['progress_percent'] = 90;
            $meta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $meta);
            @unlink($paths['assembled_part']);
            @unlink($assembledPath);
            $assembled = @fopen($paths['assembled_part'], 'xb');
            if ($assembled === false) throw new RuntimeException('Impossible de préparer l’assemblage.');
            @chmod($paths['assembled_part'], 0600);
            $wholeHash = hash_init('sha256');
            $written = 0;
            $progressStep = max(1, (int)floor($totalChunks / 100));
            try {
                for ($index = 0; $index < $totalChunks; $index++) {
                    if (is_file($paths['cancel'])) throw new RuntimeException('__UPLOAD_CANCELLED__');
                    $chunkPath = $paths['prefix'] . $index;
                    $digestPath = $chunkPath . '.sha256';
                    if (is_link($chunkPath) || is_link($digestPath) || !is_file($chunkPath) || !is_file($digestPath)) {
                        throw new RuntimeException('Un ou plusieurs morceaux sont manquants.');
                    }
                    $expectedHash = trim((string)@file_get_contents($digestPath, false, null, 0, 65));
                    if (!preg_match('/^[a-f0-9]{64}$/D', $expectedHash)) throw new RuntimeException('Hash de morceau invalide.');
                    $expectedLength = min(CHUNK_SIZE, $fileSize - ($index * CHUNK_SIZE));
                    $chunkInput = @fopen($chunkPath, 'rb');
                    if ($chunkInput === false) throw new RuntimeException('Lecture d’un morceau impossible.');
                    try {
                        $chunkHash = CryptoManager::decryptTemporaryChunkStream(
                            $chunkInput,
                            $assembled,
                            $temporaryDek,
                            $uploadContext,
                            $index,
                            $expectedLength,
                            $wholeHash
                        );
                    } finally {
                        fclose($chunkInput);
                    }
                    if (!hash_equals($expectedHash, $chunkHash)) throw new RuntimeException('Le hash d’un morceau ne correspond pas.');
                    $written += $expectedLength;
                    if (($index + 1) % $progressStep === 0 || $index === $totalChunks - 1) {
                        $meta['progress_chunks'] = $index + 1;
                        $meta['progress_percent'] = 90 + (4 * (($index + 1) / $totalChunks));
                        $meta['updated_at'] = time();
                        UploadStorage::writeJson($paths['meta'], $meta);
                    }
                }
                if ($written !== $fileSize || !fflush($assembled)) throw new RuntimeException('Assemblage du fichier incomplet.');
                if (function_exists('fsync') && !@fsync($assembled)) throw new RuntimeException('Synchronisation de l’assemblage impossible.');
            } finally {
                fclose($assembled);
            }
            if (!@rename($paths['assembled_part'], $assembledPath)) throw new RuntimeException('Impossible de valider le fichier assemblé.');
            @chmod($assembledPath, 0600);

            $meta['phase'] = 'mime_check';
            $meta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $meta);
            $mimeType = UploadPolicy::validatedMime($assembledPath, $extension);
            if ($mimeType === null) throw new RuntimeException('__MIME_REJECTED__');
            $plainHash = hash_final($wholeHash);
            $meta['mime_type'] = $mimeType;
            $meta['plain_sha256'] = $plainHash;
            $meta['state'] = 'encrypting';
            $meta['phase'] = 'encrypting';
            $meta['progress_percent'] = 94;
            $meta['progress_bytes'] = 0;
            $meta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $meta);
            $state = 'encrypting';

        }

        if (is_file($paths['cancel'])) throw new RuntimeException('__UPLOAD_CANCELLED__');
        $mimeType = (string)($meta['mime_type'] ?? '');
        $plainHash = (string)($meta['plain_sha256'] ?? '');
        if (!is_file($assembledPath) || !preg_match('/^[a-f0-9]{64}$/D', $plainHash)
            || UploadPolicy::validatedMime($assembledPath, $extension) !== $mimeType) {
            throw new RuntimeException('Le fichier temporaire de finalisation est invalide.');
        }

        $storageName = (string)($meta['storage_name'] ?? '');
        if ($storageName !== '' && preg_match('/^[a-f0-9]{64}\.[a-z0-9]{1,20}$/D', $storageName)) {
            $alreadyRecorded = $fileManager->getFileByFilename($storageName);
            if (is_array($alreadyRecorded) && (int)($alreadyRecorded['user_id'] ?? 0) === $userId) {
                $response = ['success' => true, 'complete' => true, 'fileSize' => (int)$fileSize, 'fileId' => (int)$alreadyRecorded['id']];
                UploadStorage::writeJson($paths['done'], ['transfer' => $transfer, 'response' => $response]);
                UploadStorage::removeTransferFiles($paths['prefix']);
                @unlink($paths['meta']);
                $processed++;
                continue;
            }
        } else {
            $storageName = bin2hex(random_bytes(32)) . '.' . $extension;
            $meta['storage_name'] = $storageName;
            UploadStorage::writeJson($paths['meta'], $meta);
        }

        $uploadDirectory = realpath(UPLOAD_DIR);
        if ($uploadDirectory === false) throw new RuntimeException('Stockage final inaccessible.');
        $finalPath = $uploadDirectory . DIRECTORY_SEPARATOR . $storageName;
        $finalPart = $uploadDirectory . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part';
        if (is_link($finalPath) || is_link($finalPart)) throw new RuntimeException('Chemin final invalide.');
        @unlink($finalPart);
        @unlink($finalPath);
        $fileCrypto = CryptoManager::newDataKey('file:' . $storageName);
        $lastProgressBytes = 0;
        $cryptoResult = CryptoManager::encryptFile(
            $assembledPath,
            $finalPart,
            $fileCrypto['dek'],
            ENCRYPTION_BLOCK_SIZE,
            static function (int $written, int $total) use (&$meta, &$lastProgressBytes, $paths): void {
                if (is_file($paths['cancel'])) throw new RuntimeException('__UPLOAD_CANCELLED__');
                $step = max(1048576, (int)floor($total / 100));
                if ($written === $total || $written - $lastProgressBytes >= $step) {
                    $meta['progress_bytes'] = $written;
                    $meta['progress_percent'] = 94 + (5 * ($total > 0 ? $written / $total : 1));
                    $meta['phase'] = 'encrypting';
                    $meta['updated_at'] = time();
                    UploadStorage::writeJson($paths['meta'], $meta);
                    $lastProgressBytes = $written;
                }
            }
        );
        @chmod($finalPart, 0600);
        if ((int)$cryptoResult['plain_size'] !== (int)$fileSize || !hash_equals($plainHash, (string)$cryptoResult['sha256'])) {
            @unlink($finalPart);
            throw new RuntimeException('La vérification SHA-256 du fichier a échoué.');
        }
        if (!@rename($finalPart, $finalPath)) {
            @unlink($finalPart);
            throw new RuntimeException('Publication atomique du fichier impossible.');
        }

        $cryptoData = [
            'wrapped_dek' => $fileCrypto['wrapped_dek'],
            'version' => 1,
            'block_size' => $cryptoResult['block_size'],
            'sha256' => $cryptoResult['sha256'],
        ];
        try {
            $record = $fileManager->recordUpload($storageName, $userId, (int)$fileSize, $originalName, (int)$folderId, $cryptoData, $mimeType);
        } catch (Throwable $e) {
            $record = $fileManager->getFileByFilename($storageName) ?? [];
            if ((int)($record['user_id'] ?? 0) !== $userId) {
                @unlink($finalPath);
                throw $e;
            }
        }
        $response = ['success' => true, 'complete' => true, 'fileSize' => (int)$fileSize, 'fileId' => (int)($record['id'] ?? 0)];
        UploadStorage::writeJson($paths['done'], ['transfer' => $transfer, 'response' => $response]);
        UploadFinalizer::log($userId, $fileId, 'Transfert finalisé avec succès.');
        @unlink($assembledPath);
        UploadStorage::removeTransferFiles($paths['prefix']);
        @unlink($paths['meta']);
        $processed++;
    } catch (Throwable $e) {
        $meta = UploadStorage::readJson($paths['meta']) ?? [];
        $state = (string)($meta['state'] ?? $state ?? 'queued');
        $knownStorageName = (string)($meta['storage_name'] ?? '');
        if ($fileManager instanceof FileManager && $knownStorageName !== '' && preg_match('/^[a-f0-9]{64}\.[a-z0-9]{1,20}$/D', $knownStorageName)) {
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
                if ($knownRecord === null) {
                    $uploadDirectory = realpath(UPLOAD_DIR);
                    if ($uploadDirectory !== false) @unlink($uploadDirectory . DIRECTORY_SEPARATOR . $knownStorageName);
                }
            } catch (Throwable $recoveryError) {
                UploadFinalizer::log($userId, $fileId, 'Réconciliation SQL reportée : ' . $recoveryError->getMessage());
            }
        }
        if ($e->getMessage() === '__UPLOAD_CANCELLED__') {
            @unlink($paths['assembled']);
            @unlink($paths['assembled_part']);
            UploadStorage::removeTransferFiles($paths['prefix']);
            @unlink(rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part');
            @unlink($paths['meta']);
            @unlink($paths['cancel']);
            UploadFinalizer::log($userId, $fileId, 'Transfert annulé par le propriétaire.');
        } else {
            $message = $e->getMessage();
            unset($meta['worker_started_at']);
            $attempts = max(1, (int)($meta['attempt_count'] ?? 1));
            $age = time() - (int)($meta['created_at'] ?? time());
            $permanent = UploadFinalizer::isPermanentFailure($message);
            $exhausted = $attempts >= UPLOAD_FINALIZE_MAX_ATTEMPTS || $age >= UPLOAD_RESUME_TTL;
            UploadFinalizer::log($userId, $fileId, 'Finalisation échouée (' . ($permanent ? 'définitive' : 'temporaire') . ', tentative ' . $attempts . '): ' . $message);
            @unlink(rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part');

            if ($permanent || $exhausted) {
                @unlink($paths['assembled']);
                @unlink($paths['assembled_part']);
                if ($knownStorageName !== '' && preg_match('/^[a-f0-9]{64}\.[a-z0-9]{1,20}$/D', $knownStorageName)) {
                    $uploadDirectory = realpath(UPLOAD_DIR);
                    if ($uploadDirectory !== false) @unlink($uploadDirectory . DIRECTORY_SEPARATOR . $knownStorageName);
                }
                $meta['state'] = 'failed';
                $meta['phase'] = 'failed';
                $meta['error'] = UploadFinalizer::userMessage($message);
                $meta['last_error'] = substr($message, 0, 1000);
                UploadStorage::removeTransferFiles($paths['prefix']);
            } else {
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

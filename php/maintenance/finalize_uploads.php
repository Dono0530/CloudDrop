<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../includes/FileManager.php';
require_once __DIR__ . '/../../includes/UploadPolicy.php';
require_once __DIR__ . '/../../includes/UploadStorage.php';
require_once __DIR__ . '/../../includes/CryptoManager.php';

set_time_limit(0);
ignore_user_abort(true);

try {
    UploadStorage::ensureDirectories();
} catch (Throwable $e) {
    fwrite(STDERR, 'Stockage indisponible : ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
if (!CryptoManager::isRequired() || !class_exists('finfo')) {
    fwrite(STDERR, "Le chiffrement et l'extension Fileinfo sont requis pour finaliser les uploads.\n");
    exit(1);
}

$tempDirectory = rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$finalizeLockPath = $tempDirectory . '.finalize.lock';
$finalizeLock = UploadStorage::lock($finalizeLockPath, true);
if ($finalizeLock === false) {
    fwrite(STDERR, "Impossible de verrouiller la file de finalisation.\n");
    exit(1);
}

$fileManager = new FileManager();
$entries = scandir($tempDirectory);
if (!is_array($entries)) {
    flock($finalizeLock, LOCK_UN);
    fclose($finalizeLock);
    fwrite(STDERR, "Impossible de lire la file de finalisation.\n");
    exit(1);
}

$processed = 0;
foreach ($entries as $entry) {
    if (!preg_match('/^(\d{1,10})_([a-f0-9]{32,64})\.meta$/D', $entry, $matches)) continue;
    $userId = (int)$matches[1];
    $fileId = $matches[2];
    $paths = UploadStorage::paths($userId, $fileId);
    $meta = UploadStorage::readJson($paths['meta']);
    if (!is_array($meta) || !in_array((string)($meta['state'] ?? ''), ['queued', 'assembling', 'encrypting'], true)) continue;
    $transferLock = UploadStorage::lock($paths['lock'], true);
    if ($transferLock === false) continue;

    try {
        $meta = UploadStorage::readJson($paths['meta']);
        if (!is_array($meta)) continue;
        $state = (string)($meta['state'] ?? '');
        if (!in_array($state, ['queued', 'assembling', 'encrypting'], true)) continue;
        if (is_file($paths['cancel'])) {
            @unlink($paths['assembled']);
            @unlink($paths['assembled_part']);
            UploadStorage::removeTransferFiles($paths['prefix']);
            $meta['state'] = 'cancelled';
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

            $mimeType = UploadPolicy::validatedMime($assembledPath, $extension);
            if ($mimeType === null) throw new RuntimeException('__MIME_REJECTED__');
            $plainHash = hash_final($wholeHash);
            $meta['mime_type'] = $mimeType;
            $meta['plain_sha256'] = $plainHash;
            $meta['state'] = 'encrypting';
            $meta['progress_percent'] = 94;
            $meta['progress_bytes'] = 0;
            $meta['updated_at'] = time();
            UploadStorage::writeJson($paths['meta'], $meta);
            $state = 'encrypting';

            // Once the verified plaintext assembly exists, discard encrypted chunks to cap peak temp usage at 2x file size.
            for ($index = 0; $index < $totalChunks; $index++) {
                @unlink($paths['prefix'] . $index);
                @unlink($paths['prefix'] . $index . '.sha256');
            }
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
        @unlink($assembledPath);
        UploadStorage::removeTransferFiles($paths['prefix']);
        @unlink($paths['meta']);
        $processed++;
    } catch (Throwable $e) {
        $meta = UploadStorage::readJson($paths['meta']) ?? [];
        $knownStorageName = (string)($meta['storage_name'] ?? '');
        if ($knownStorageName !== '' && preg_match('/^[a-f0-9]{64}\.[a-z0-9]{1,20}$/D', $knownStorageName)) {
            $lookupSucceeded = false;
            $knownRecord = null;
            try {
                $knownRecord = $fileManager->getFileByFilename($knownStorageName);
                $lookupSucceeded = true;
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
                    $processed++;
                    continue;
                }
            } catch (Throwable $recoveryError) {
                error_log('CloudDrop upload finalization recovery failed: ' . $recoveryError->getMessage());
            }
            if ($lookupSucceeded && $knownRecord === null) {
                $uploadDirectory = realpath(UPLOAD_DIR);
                if ($uploadDirectory !== false) @unlink($uploadDirectory . DIRECTORY_SEPARATOR . $knownStorageName);
            }
        }
        if ($e->getMessage() === '__UPLOAD_CANCELLED__') {
            @unlink($paths['assembled']);
            @unlink($paths['assembled_part']);
            UploadStorage::removeTransferFiles($paths['prefix']);
            $meta['state'] = 'cancelled';
            $meta['error'] = 'Transfert annulé';
        } else {
            if ($e->getMessage() === '__MIME_REJECTED__') {
                $error = 'Le contenu du fichier ne correspond pas à son extension';
            } elseif (str_contains($e->getMessage(), 'SHA-256')) {
                $error = 'La vérification d’intégrité du fichier a échoué';
            } else {
                $error = 'La finalisation a échoué. Vous pouvez réessayer le transfert.';
            }
            error_log('CloudDrop upload finalization failed: ' . $e->getMessage());
            @unlink($paths['assembled']);
            @unlink($paths['assembled_part']);
            $finalPart = rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $userId . '_' . $fileId . '.part';
            @unlink($finalPart);
            $meta['state'] = 'failed';
            $meta['error'] = $error;
            UploadStorage::removeTransferFiles($paths['prefix']);
        }
        $meta['updated_at'] = time();
        try {
            UploadStorage::writeJson($paths['meta'], $meta);
        } catch (Throwable $writeError) {
            error_log('CloudDrop upload finalization state write failed: ' . $writeError->getMessage());
        }
    } finally {
        flock($transferLock, LOCK_UN);
        fclose($transferLock);
    }
}

flock($finalizeLock, LOCK_UN);
fclose($finalizeLock);
fwrite(STDOUT, "Transferts finalisés : {$processed}.\n");

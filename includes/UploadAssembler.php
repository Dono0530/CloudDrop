<?php
declare(strict_types=1);

require_once __DIR__ . '/CryptoManager.php';
require_once __DIR__ . '/UploadPolicy.php';

/** Verifies, hashes, classifies, and encrypts temporary chunks in one pass. */
final class UploadAssembler
{
    /**
     * @param array{prefix:string} $paths
     * @param callable(int,int):void|null $onProgress
     * @return array{plain_size:int,sha256:string,block_size:int,mime_type:string,risk_level:string}
     */
    public static function encryptChunks(
        array $paths,
        string $destinationPath,
        string $temporaryDek,
        string $fileDek,
        string $uploadContext,
        string $originalName,
        int $fileSize,
        int $totalChunks,
        string $cancelPath,
        ?callable $onProgress = null,
    ): array {
        if ($fileSize < 1 || $totalChunks < 1 || strlen($temporaryDek) !== 32 || strlen($fileDek) !== 32) {
            throw new RuntimeException('Paramètres de transfert invalides.');
        }
        $writer = CryptoManager::createWriter($destinationPath, $fileDek, $fileSize, ENCRYPTION_BLOCK_SIZE);
        $written = 0;
        $progressStep = max(1, (int)floor($totalChunks / 100));
        $sample = '';
        try {
            for ($index = 0; $index < $totalChunks; $index++) {
                if (is_file($cancelPath)) throw new RuntimeException('__UPLOAD_CANCELLED__');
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
                        $writer,
                        $temporaryDek,
                        $uploadContext,
                        $index,
                        $expectedLength,
                        null,
                        $sample
                    );
                } finally {
                    fclose($chunkInput);
                }
                if (!hash_equals($expectedHash, $chunkHash)) throw new RuntimeException('Le hash d’un morceau ne correspond pas.');
                $written += $expectedLength;
                if (($index + 1) % $progressStep === 0 || $index === $totalChunks - 1) {
                    if ($onProgress !== null) $onProgress($index + 1, $totalChunks);
                }
            }
            if ($written !== $fileSize) throw new RuntimeException('Assemblage du fichier incomplet.');
            $encrypted = $writer->finish();
        } catch (Throwable $e) {
            $writer->abort();
            @unlink($destinationPath);
            throw $e;
        }

        if ($encrypted['plain_size'] !== $fileSize) throw new RuntimeException('Assemblage du fichier incomplet.');
        $mime = UploadPolicy::detectMimeContent($sample) ?? 'application/octet-stream';
        return $encrypted + [
            'mime_type' => $mime,
            'risk_level' => UploadPolicy::riskLevel($originalName, $mime),
        ];
    }
}

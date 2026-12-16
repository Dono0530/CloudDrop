<?php
declare(strict_types=1);

/** Résout et sert un fichier CloudDrop, chiffré ou explicitement legacy en migration. */
final class FileStream
{
    /** @param array<string,mixed> $file */
    public static function resolvePath(array $file): string
    {
        $uploadDirectory = realpath(UPLOAD_DIR);
        $filename = basename((string)($file['filename'] ?? ''));
        if ($uploadDirectory === false || $filename === '' || $filename === '.' || $filename === '..') {
            throw new RuntimeException('Fichier introuvable.');
        }
        $base = $uploadDirectory . DIRECTORY_SEPARATOR;
        if (is_link($base . $filename)) throw new RuntimeException('Lien symbolique refusé.');
        $path = realpath($base . $filename);
        if ($path === false || !is_file($path) || is_link($path) || !str_starts_with($path, $base)) {
            throw new RuntimeException('Fichier introuvable.');
        }
        return $path;
    }

    /** @param array<string,mixed> $file */
    public static function plainSize(array $file, string $path): int
    {
        if (($file['encryption_state'] ?? '') === 'encrypted') return CryptoManager::plainSize($path);
        if (CryptoManager::isRequired()) throw new RuntimeException('Fichier non migré vers le stockage chiffré.');
        $size = filesize($path);
        if ($size === false || $size < 1) throw new RuntimeException('Taille de fichier invalide.');
        return $size;
    }

    /** Call after authorization and validation, with the content headers already set. */
    public static function send(array $file, string $path, HttpByteRange $range): bool
    {
        $range->sendHeaders();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD' || $range->length() === 0) return true;
        $output = fopen('php://output', 'wb');
        if ($output === false) return false;
        try {
            return self::streamRange($file, $path, $range->start, $range->end, $output) === $range->length();
        } catch (Throwable $e) {
            error_log('CloudDrop file stream failed: ' . get_class($e));
            return false;
        } finally {
            fclose($output);
        }
    }

    /** @param array<string,mixed> $file */
    public static function streamRange(array $file, string $path, int $start, int $end, $output): int
    {
        if (($file['encryption_state'] ?? '') === 'encrypted') {
            $wrappedDek = (string)($file['encrypted_dek'] ?? '');
            if ($wrappedDek === '') throw new RuntimeException('Clé de fichier manquante.');
            return CryptoManager::streamRange($path, $wrappedDek, 'file:' . (string)$file['filename'], $start, $end, $output);
        }
        if (CryptoManager::isRequired()) throw new RuntimeException('Fichier non migré vers le stockage chiffré.');
        $input = fopen($path, 'rb');
        if ($input === false || fseek($input, $start) !== 0) {
            if (is_resource($input)) fclose($input);
            throw new RuntimeException('Lecture du fichier impossible.');
        }
        try {
            $remaining = $end - $start + 1;
            while ($remaining > 0 && !feof($input)) {
                $chunk = fread($input, min(65536, $remaining));
                if ($chunk === false || $chunk === '') throw new RuntimeException('Lecture du fichier incomplète.');
                $offset = 0;
                while ($offset < strlen($chunk)) {
                    $written = fwrite($output, substr($chunk, $offset));
                    if ($written === false || $written === 0) throw new RuntimeException('Écriture de la réponse impossible.');
                    $offset += $written;
                }
                $remaining -= strlen($chunk);
            }
            if ($remaining !== 0) throw new RuntimeException('Lecture du fichier incomplète.');
            return $end - $start + 1;
        } finally {
            fclose($input);
        }
    }
}

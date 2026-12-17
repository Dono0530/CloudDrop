<?php
declare(strict_types=1);

/** Petits utilitaires pour le stockage privé des blocs et de l'état d'upload. */
final class UploadStorage
{
    // Une réservation de disque reste valable 10 min, même quand le navigateur a fermé.
    public const RECEIVING_IDLE_SECONDS = 120;

    /** À appeler sous le verrou utilisateur avant un départ ou une reprise inactive. */
    public static function hasFreeTransferSlot(int $userId, string $currentPath, int $now): bool
    {
        $pattern = rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $userId . '_*.meta';
        $files = glob($pattern);
        if ($files === false) throw new RuntimeException('Liste des transferts indisponible.');
        $active = 0;
        foreach ($files as $path) {
            if ($path === $currentPath || is_link($path)
                || !preg_match('/^\d+_([a-f0-9]{32,64})\.meta$/D', basename($path), $match)) continue;
            $meta = self::readJson($path);
            if ($meta === null) {
                if (!is_file($path)) continue;
                throw new RuntimeException('État du transfert illisible.');
            }
            $age = $now - max((int)($meta['updated_at'] ?? 0), (int)@filemtime($path));
            $state = $meta['state'] ?? 'receiving';
            if ($age >= UPLOAD_RESUME_TTL || is_file(self::paths($userId, $match[1])['cancel'])) continue;
            if ($state === 'receiving' && $age >= self::RECEIVING_IDLE_SECONDS) continue;
            if (!in_array($state, ['receiving', 'queued', 'assembling', 'encrypting', 'retry_wait'], true)) continue;
            if (++$active >= UPLOAD_CONCURRENT_LIMIT) return false;
        }
        return true;
    }

    /** Called under the transfer lock. Only the contiguous, committed prefix advances.
     * A final pass catches vanished files or a stale cursor after a crash.
     * The finalizer still verifies the actual content of each encrypted record.
     */
    public static function advanceCursor(array &$meta, string $prefix, int $count, int &$checks = 0): bool
    {
        if ($count < 1) throw new InvalidArgumentException('Nombre de morceaux invalide');
        $cursor = (int)($meta['cursor'] ?? 0);
        if ($cursor < 0 || $cursor > $count) $cursor = 0;
        for ($i = $cursor; $i < $count; $i++) {
            $checks++;
            if (self::chunkDigest($prefix . $i) === null) {
                $meta['cursor'] = $i;
                return false;
            }
        }
        for ($i = 0; $i < $cursor; $i++) {
            $checks++;
            if (self::chunkDigest($prefix . $i) === null) {
                $meta['cursor'] = $i;
                return false;
            }
        }
        $meta['cursor'] = $count;
        return true;
    }

    public static function matchLegacyName(?array $meta, string $originalName, array $transferData): array
    {
        if (is_array($meta) && !isset($meta['name_encoding'])) {
            // Les anciens clients enregistraient le nom encodé par encodeURIComponent.
            $legacyName = strtr(rawurlencode($originalName), ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*']);
            if (($meta['transfer']['original_name_hash'] ?? '') === hash('sha256', $legacyName)) {
                $transferData['original_name_hash'] = $meta['transfer']['original_name_hash'];
            }
        }
        return $transferData;
    }

    public static function chunkDigest(string $path): ?string
    {
        $digest = $path . '.sha256';
        if (is_link($path) || is_link($digest) || !is_file($path) || !is_file($digest)) return null;
        $hash = @file_get_contents($digest, false, null, 0, 65);
        return is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) ? $hash : null;
    }

    /** @return array{temporary:int,final:int} */
    public static function reservationBudget(int $fileSize, int $totalChunks): array
    {
        if ($fileSize < 1 || $fileSize > MAX_FILE_SIZE || $totalChunks < 1
            || $totalChunks !== (int)ceil($fileSize / CHUNK_SIZE)) {
            throw new InvalidArgumentException('Paramètres de réservation invalides.');
        }

        return [
            'temporary' => (2 * $fileSize) + (28 * (int)ceil($fileSize / 65536)) + (24 * $totalChunks) + 1048576,
            'final' => $fileSize + 32 + (16 * (int)ceil($fileSize / ENCRYPTION_BLOCK_SIZE)) + 1048576,
        ];
    }

    public static function ensureDirectories(): void
    {
        foreach ([UPLOAD_DIR, TEMP_DIR, UPLOAD_LOCK_DIR] as $directory) {
            $path = rtrim($directory, DIRECTORY_SEPARATOR);
            if ($path === '' || is_link($path)) throw new RuntimeException('Chemin de stockage invalide.');
            if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
                throw new RuntimeException('Stockage indisponible.');
            }
            @chmod($path, 0700);
            $resolved = realpath($path);
            $webRoot = realpath(ABSPATH);
            if ($resolved === false || $webRoot === false) throw new RuntimeException('Chemin de stockage inaccessible.');
            $webRootPrefix = rtrim($webRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            $resolvedPrefix = rtrim($resolved, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (stripos($resolvedPrefix, $webRootPrefix) === 0) {
                throw new RuntimeException('Le stockage doit être placé hors de la racine web.');
            }
        }
    }

    /** @return array{prefix:string,meta:string,done:string,lock:string,user_lock:string,assembled:string,assembled_part:string,cancel:string} */
    public static function paths(int $userId, string $fileId): array
    {
        if ($userId <= 0 || !preg_match('/^[a-f0-9]{32,64}$/D', $fileId)) throw new InvalidArgumentException('Identifiant d’upload invalide.');
        $directory = rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $lockDirectory = self::lockDirectoryPath();
        $prefix = $directory . $userId . '_' . $fileId . '_';
        return [
            'prefix' => $prefix,
            'meta' => $directory . $userId . '_' . $fileId . '.meta',
            'done' => $directory . $userId . '_' . $fileId . '.done',
            'lock' => $lockDirectory . $userId . '_' . $fileId . '.transfer.lock',
            'user_lock' => $lockDirectory . $userId . '.user.lock',
            'assembled' => $prefix . 'assembled',
            'assembled_part' => $prefix . 'assembled.part',
            'cancel' => $prefix . 'cancel',
        ];
    }

    public static function userChunkSlotLockPath(int $userId, int $slot): string
    {
        if ($userId <= 0 || $slot < 0) throw new InvalidArgumentException('Verrou de morceau invalide.');
        return self::lockDirectoryPath() . '.' . $userId . '_chunk_slot_' . $slot . '.lock';
    }

    public static function transferChunkSlotLockPath(int $userId, string $fileId, int $slot): string
    {
        if ($userId <= 0 || !preg_match('/^[a-f0-9]{32,64}$/D', $fileId) || $slot < 0) {
            throw new InvalidArgumentException('Verrou de morceau invalide.');
        }
        return self::lockDirectoryPath() . $userId . '_' . $fileId . '_chunk_slot_' . $slot . '.lock';
    }

    public static function chunkLockPath(int $userId, string $fileId, int $chunkIndex): string
    {
        if ($userId <= 0 || !preg_match('/^[a-f0-9]{32,64}$/D', $fileId) || $chunkIndex < 0) {
            throw new InvalidArgumentException('Verrou de morceau invalide.');
        }
        return self::lockDirectoryPath() . $userId . '_' . $fileId . '_chunk_' . $chunkIndex . '.lock';
    }

    private static function lockDirectoryPath(): string
    {
        return rtrim(UPLOAD_LOCK_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    /** Déplace hors de TEMP_DIR un ancien verrou inactif, sans casser flock. */
    public static function moveLegacyLock(string $path): bool
    {
        if (is_link($path) || !is_file($path)) return false;
        $handle = self::lock($path, true);
        if ($handle === false) return false;
        try {
            if (is_link($path) || !is_file($path)) return false;
            $destination = self::lockDirectoryPath() . 'legacy_' . hash('sha256', $path) . '.lock';
            if (file_exists($destination)) return false;
            return @rename($path, $destination);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Déplace hors de TEMP_DIR les verrous laissés par les versions précédentes. */
    public static function moveLegacyLocksForUser(int $userId): int
    {
        if ($userId <= 0) return 0;
        $directory = rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $entries = @scandir($directory);
        if (!is_array($entries)) return 0;
        $moved = 0;

        foreach ($entries as $entry) {
            if (preg_match('/^' . preg_quote((string)$userId, '/') . '_([a-f0-9]{32,64})_(.+)$/D', $entry, $matches)) {
                if (!str_ends_with($entry, '.lock') && !str_ends_with($entry, '_lock')) continue;
                $metaPath = $directory . $userId . '_' . $matches[1] . '.meta';
                if (is_file($metaPath)) continue;
                if (self::moveLegacyLock($directory . $entry)) $moved++;
                continue;
            }

            if ($entry === $userId . '.lock' || preg_match('/^\.' . preg_quote((string)$userId, '/') . '_chunk_slot_\d+\.lock$/D', $entry)) {
                $activeTransfers = glob($directory . $userId . '_*.meta') ?: [];
                if ($activeTransfers !== []) continue;
                if (self::moveLegacyLock($directory . $entry)) $moved++;
            }
        }
        return $moved;
    }

    /** @return array<string,mixed>|null */
    public static function readJson(string $path): ?array
    {
        if (!is_file($path) || is_link($path)) return null;
        $json = @file_get_contents($path, false, null, 0, 32768);
        if (!is_string($json)) return null;
        try {
            $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($value) ? $value : null;
    }

    /** Écriture atomique des petites métadonnées privées. @param array<string,mixed> $value */
    public static function writeJson(string $path, array $value): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) throw new RuntimeException('Impossible d’écrire les métadonnées d’upload.');
        @chmod($temporary, 0600);
        try {
            $offset = 0;
            while ($offset < strlen($json)) {
                $written = fwrite($handle, substr($json, $offset));
                if ($written === false || $written === 0) throw new RuntimeException('Écriture des métadonnées incomplète.');
                $offset += $written;
            }
            if (!fflush($handle)) throw new RuntimeException('Synchronisation des métadonnées impossible.');
        } finally {
            fclose($handle);
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Remplacement des métadonnées impossible.');
        }
        @chmod($path, 0600);
    }

    /** @return resource|false */
    public static function lock(string $path, bool $nonBlocking = false)
    {
        if (is_link($path)) return false;
        $handle = @fopen($path, 'c');
        if ($handle === false) return false;
        @chmod($path, 0600);
        $operation = LOCK_EX | ($nonBlocking ? LOCK_NB : 0);
        if (!flock($handle, $operation)) {
            fclose($handle);
            return false;
        }
        return $handle;
    }

    public static function removeTransferFiles(string $prefix, bool $keepMeta = false, bool $keepDone = false): int
    {
        $removed = 0;
        foreach (glob($prefix . '*') ?: [] as $path) {
            if (is_link($path) || !is_file($path)) continue;
            if ($keepMeta && preg_match('/\.meta$/D', $path)) continue;
            if ($keepDone && preg_match('/\.done$/D', $path)) continue;
            if (str_ends_with($path, 'lock') || $path === $prefix . 'cancel') continue;
            if (@unlink($path)) $removed++;
        }
        return $removed;
    }
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/UploadStorage.php';

/** Starts immediate upload finalization while leaving the queue recoverable. */
final class UploadFinalizer
{
    public static function canProcessUser(int $userId): bool
    {
        if ($userId <= 0) return false;
        try {
            return Database::getInstance()->fetchOne(
                'SELECT id FROM users WHERE id = ? AND (is_banned = 0 OR (banned_until IS NOT NULL AND banned_until <= NOW())) LIMIT 1',
                [$userId]
            ) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    public static function recoverFailed(int $userId, string $fileId): bool
    {
        $paths = UploadStorage::paths($userId, $fileId);
        $lock = UploadStorage::lock($paths['lock'], true);
        if ($lock === false) return false;
        try {
            if (!self::canProcessUser($userId)) return false;
            $meta = UploadStorage::readJson($paths['meta']);
            if (!is_array($meta) || ($meta['state'] ?? '') !== 'failed' || is_file($paths['cancel'])) return false;
            $fileSize = filter_var($meta['transfer']['file_size'] ?? null, FILTER_VALIDATE_INT);
            $totalChunks = filter_var($meta['transfer']['total_chunks'] ?? null, FILTER_VALIDATE_INT);
            if ($fileSize === false || $totalChunks === false || $fileSize < 1 || $totalChunks < 1) return false;

            $assembledReady = is_file($paths['assembled']) && !is_link($paths['assembled'])
                && (int)@filesize($paths['assembled']) === (int)$fileSize
                && preg_match('/^[a-f0-9]{64}$/D', (string)($meta['sha256'] ?? $meta['plain_sha256'] ?? ''))
                && is_string($meta['mime_type'] ?? null);
            $chunksReady = true;
            for ($index = 0; $index < (int)$totalChunks; $index++) {
                $chunk = $paths['prefix'] . $index;
                $digestPath = $chunk . '.sha256';
                $digest = is_file($digestPath) && !is_link($digestPath)
                    ? trim((string)@file_get_contents($digestPath, false, null, 0, 65)) : '';
                if (!is_file($chunk) || is_link($chunk) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
                    $chunksReady = false;
                    break;
                }
            }
            if (!$assembledReady && !$chunksReady) return false;

            $meta['state'] = $assembledReady ? 'encrypting' : 'queued';
            $meta['phase'] = $assembledReady ? 'encrypting' : 'queued';
            $meta['error'] = 'Reprise automatique du transfert conservé.';
            $meta['updated_at'] = time();
            $meta['attempt_count'] = min(max(0, (int)($meta['attempt_count'] ?? 0)), UPLOAD_FINALIZE_MAX_ATTEMPTS - 1);
            unset($meta['retry_after'], $meta['worker_started_at']);
            UploadStorage::writeJson($paths['meta'], $meta);
            self::log($userId, $fileId, 'Transfert en échec réactivé car ses morceaux ou son assemblage sont encore présents.');
            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function dispatch(int $userId, string $fileId, int $fileSize): bool
    {
        $paths = UploadStorage::paths($userId, $fileId);
        $lock = UploadStorage::lock($paths['lock'], true);
        if ($lock === false) return false;
        if (!self::canProcessUser($userId)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            return false;
        }
        $meta = UploadStorage::readJson($paths['meta']);
        if (!is_array($meta)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            return false;
        }
        $state = (string)($meta['state'] ?? '');
        $allowedStates = ['queued', 'assembling', 'encrypting', 'retry_wait'];
        if (!in_array($state, $allowedStates, true)
            || ($state === 'retry_wait' && (int)($meta['retry_after'] ?? 0) > time())
            || (int)($meta['worker_started_at'] ?? 0) > time() - 60) {
            flock($lock, LOCK_UN);
            fclose($lock);
            return false;
        }
        $meta['worker_started_at'] = time();
        $meta['updated_at'] = time();
        UploadStorage::writeJson($paths['meta'], $meta);
        flock($lock, LOCK_UN);
        fclose($lock);

        if ($fileSize <= UPLOAD_SYNC_FINALIZE_MAX_SIZE) {
            if (!defined('CLOUDDROP_INTERNAL_FINALIZER')) define('CLOUDDROP_INTERNAL_FINALIZER', true);
            if (!defined('CLOUDDROP_FINALIZER_TRANSFER')) {
                define('CLOUDDROP_FINALIZER_TRANSFER', ['user_id' => $userId, 'file_id' => $fileId]);
            }
            require __DIR__ . '/../php/maintenance/finalize_uploads.php';
            return is_file($paths['done']);
        }

        if (!self::spawn($userId, $fileId)) {
            self::defer($userId, $fileId, 'Démarrage du worker détaché impossible; le navigateur relancera la finalisation par polling.');
            return false;
        }
        return false;
    }

    public static function defer(int $userId, string $fileId, string $message): void
    {
        try {
            $paths = UploadStorage::paths($userId, $fileId);
            $lock = UploadStorage::lock($paths['lock']);
            if ($lock === false) return;
            try {
                if (!self::canProcessUser($userId)) return;
                $meta = UploadStorage::readJson($paths['meta']);
                if (!is_array($meta)) return;
                $state = (string)($meta['state'] ?? 'queued');
                $retryState = $state === 'retry_wait' ? (string)($meta['retry_state'] ?? 'queued') : $state;
                if (!in_array($retryState, ['queued', 'assembling', 'encrypting'], true)) $retryState = 'queued';
                $attempts = max(0, (int)($meta['attempt_count'] ?? 0));
                $meta['last_error'] = substr($message, 0, 1000);
                $meta['error'] = self::userMessage($message);
                $meta['updated_at'] = time();
                $meta['state'] = 'retry_wait';
                $meta['phase'] = 'retry_wait';
                $meta['retry_state'] = $retryState;
                // A failed detached launch has not consumed a worker attempt. Keep
                // the browser poll from probing the CLI binary on every request.
                $meta['retry_after'] = time() + self::retryDelay(max(3, $attempts));
                unset($meta['worker_started_at']);
                UploadStorage::writeJson($paths['meta'], $meta);
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (Throwable $e) {
            self::log($userId, $fileId, 'Impossible d’enregistrer le report: ' . $e->getMessage());
        }
        self::log($userId, $fileId, $message);
    }

    public static function isPermanentFailure(string $message): bool
    {
        foreach ([
            '__UPLOAD_CANCELLED__', 'SHA-256', 'Paramètres de transfert invalides',
            'Un ou plusieurs morceaux sont manquants', 'Hash de morceau invalide',
            'Le hash d’un morceau ne correspond pas', 'Métadonnées chiffrées invalides',
            'Nom de fichier invalide', 'Les droits sur le dossier ont changé',
            'Le fichier temporaire de finalisation est invalide', 'Chemin final invalide',
            'Quota de stockage atteint', 'quota exceeded',
        ] as $marker) {
            if (str_contains($message, $marker)) return true;
        }
        return false;
    }

    public static function userMessage(string $message): string
    {
        if (str_contains($message, 'Schéma de base CloudDrop incomplet')) return $message;
        if (str_contains($message, 'SQLSTATE') || str_contains(strtolower($message), 'database')) {
            return 'Base de données temporairement indisponible. Nouvelle tentative automatique en cours.';
        }
        if (self::isPermanentFailure($message)) {
            return 'Le fichier est invalide ou incomplet et peut être repris tant que ses morceaux sont conservés.';
        }
        return 'Finalisation temporairement interrompue. Nouvelle tentative automatique en cours.';
    }

    public static function retryDelay(int $attempt): int
    {
        return min(300, 15 * (2 ** max(0, min(5, $attempt - 1))));
    }

    public static function log(int $userId, string $fileId, string $message): void
    {
        $line = sprintf("%s [upload:%d:%s] %s\n", gmdate('c'), $userId, $fileId, $message);
        $path = (string)UPLOAD_LOG_FILE;
        $directory = dirname($path);
        if (!is_dir($directory)) @mkdir($directory, 0700, true);
        if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== false) {
            @chmod($path, 0600);
            return;
        }
        error_log(rtrim($line));
    }

    private static function spawn(int $userId, string $fileId): bool
    {
        if (!function_exists('exec') && !function_exists('proc_open')) {
            self::log($userId, $fileId, 'exec et proc_open sont désactivées; le navigateur relancera la finalisation par polling.');
            return false;
        }

        $binary = self::resolveCliBinary();
        if ($binary === null) {
            self::log($userId, $fileId, 'Aucun binaire PHP CLI vérifié; définissez PHP_CLI_BINARY dans config/config.php.');
            return false;
        }
        $script = realpath(__DIR__ . '/../php/maintenance/finalize_uploads.php');
        if ($script === false || !is_file($script)) {
            self::log($userId, $fileId, 'Script de finalisation introuvable.');
            return false;
        }

        $command = escapeshellarg($binary) . ' ' . escapeshellarg($script)
            . ' --transfer ' . escapeshellarg((string)$userId) . ' ' . escapeshellarg($fileId)
            . ' >> ' . escapeshellarg((string)UPLOAD_LOG_FILE) . ' 2>&1 < /dev/null & echo $!';
        $output = [];
        $exitCode = 1;
        if (!self::runDetachedShell($command, $output, $exitCode)) {
            self::log($userId, $fileId, 'proc_open et exec ont échoué au lancement du worker PHP.');
            return false;
        }
        $pid = trim((string)end($output));
        if ($exitCode !== 0 || !preg_match('/^[1-9][0-9]*$/D', $pid)) {
            self::log($userId, $fileId, 'Le lancement du worker PHP détaché a échoué (code ' . $exitCode . ').');
            return false;
        }
        self::log($userId, $fileId, 'Worker de finalisation démarré (pid ' . $pid . ').');
        return true;
    }

    private static function resolveCliBinary(): ?string
    {
        if (!function_exists('exec') && !function_exists('proc_open')) return null;
        $candidates = [];
        if (defined('PHP_CLI_BINARY') && PHP_CLI_BINARY !== '') $candidates[] = (string)PHP_CLI_BINARY;
        if (PHP_SAPI === 'cli') $candidates[] = PHP_BINARY;
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $directory) {
            if ($directory === '') continue;
            foreach (['php84', 'php8.4', 'php'] as $name) $candidates[] = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        }

        foreach (array_unique($candidates) as $candidate) {
            $binary = realpath($candidate);
            if ($binary === false || !is_file($binary) || !is_executable($binary)) continue;
            if (self::isCliBinary($binary)) return $binary;
        }
        return null;
    }

    private static function isCliBinary(string $binary): bool
    {
        $probe = 'echo PHP_SAPI, ":", extension_loaded("openssl") ? "1" : "0";';
        if (function_exists('proc_open')) {
            $pipes = [];
            $process = @proc_open([$binary, '-r', $probe], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (is_resource($process)) {
                $stdout = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                return proc_close($process) === 0 && trim((string)$stdout) === 'cli:1';
            }
        }
        if (!function_exists('exec')) return false;
        $output = [];
        $exitCode = 1;
        @exec(escapeshellarg($binary) . ' -r ' . escapeshellarg($probe), $output, $exitCode);
        return $exitCode === 0 && trim(implode("\n", $output)) === 'cli:1';
    }

    /** @param list<string> $output */
    private static function runDetachedShell(string $command, array &$output, int &$exitCode): bool
    {
        if (function_exists('proc_open')) {
            $pipes = [];
            $process = @proc_open(['/bin/sh', '-c', $command], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (is_resource($process)) {
                $stdout = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                $output = array_values(array_filter(preg_split('/\R/', trim((string)$stdout . "\n" . (string)$stderr)) ?: [], static fn(string $line): bool => $line !== ''));
                return true;
            }
        }
        if (!function_exists('exec')) return false;
        @exec($command, $output, $exitCode);
        return true;
    }
}

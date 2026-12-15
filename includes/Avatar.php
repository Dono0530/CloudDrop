<?php
declare(strict_types=1);

/** Gestion sûre des photos de profil stockées hors accès HTTP direct. */
final class Avatar
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_DIMENSION = 4096;
    public const MAX_PIXELS = 16_777_216;

    /** @return array<string, array{extension:string,image_type:int}> */
    public static function allowedMimes(): array
    {
        return [
            'image/jpeg' => ['extension' => 'jpg', 'image_type' => IMAGETYPE_JPEG],
            'image/png' => ['extension' => 'png', 'image_type' => IMAGETYPE_PNG],
            'image/webp' => ['extension' => 'webp', 'image_type' => IMAGETYPE_WEBP],
        ];
    }

    public static function validFilename(?string $filename): bool
    {
        return is_string($filename)
            && preg_match('/^[a-f0-9]{48}\.(?:jpg|png|webp)$/D', $filename) === 1;
    }

    public static function newFilename(string $mime): ?string
    {
        $rule = self::allowedMimes()[$mime] ?? null;
        return $rule === null ? null : bin2hex(random_bytes(24)) . '.' . $rule['extension'];
    }

    /** Télécharge puis valide une photo Google sans suivre de redirection externe. */
    public static function importGooglePhoto(?string $url): ?string
    {
        if (!is_string($url) || strlen($url) > 4096 || !self::isGooglePhotoUrl($url) || !function_exists('curl_init')) {
            return null;
        }

        $contents = '';
        $tooLarge = false;
        $handle = curl_init($url);
        if ($handle === false) return null;
        try {
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Accept: image/jpeg, image/png, image/webp'],
                CURLOPT_USERAGENT => 'CloudDrop Google profile image',
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$contents, &$tooLarge): int {
                    if (strlen($contents) + strlen($chunk) > self::MAX_BYTES) {
                        $tooLarge = true;
                        return 0;
                    }
                    $contents .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $downloaded = curl_exec($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } catch (Throwable) {
            return null;
        } finally {
            curl_close($handle);
        }

        if ($downloaded === false || $tooLarge || $status !== 200 || $contents === '') return null;

        try {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
            $rule = is_string($mime) ? (self::allowedMimes()[$mime] ?? null) : null;
            $image = @getimagesizefromstring($contents);
            if ($rule === null || !is_array($image)
                || (int)($image[2] ?? 0) !== $rule['image_type']
                || (int)($image[0] ?? 0) < 1 || (int)($image[1] ?? 0) < 1
                || (int)$image[0] > self::MAX_DIMENSION || (int)$image[1] > self::MAX_DIMENSION
                || (int)$image[0] * (int)$image[1] > self::MAX_PIXELS) {
                return null;
            }

            $filename = self::newFilename($mime);
            if ($filename === null) return null;
            $target = self::ensureDirectory() . DIRECTORY_SEPARATOR . $filename;
            $file = @fopen($target, 'xb');
            if ($file === false) return null;
            @chmod($target, 0600);
            $written = 0;
            try {
                $length = strlen($contents);
                while ($written < $length) {
                    $count = fwrite($file, substr($contents, $written));
                    if ($count === false || $count === 0) throw new RuntimeException('Photo write failed.');
                    $written += $count;
                }
                if (!fflush($file)) throw new RuntimeException('Photo flush failed.');
            } catch (Throwable) {
                fclose($file);
                @unlink($target);
                return null;
            }
            fclose($file);
            @chmod($target, 0600);
            return $filename;
        } catch (Throwable) {
            return null;
        }
    }

    private static function isGooglePhotoUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url)) return false;
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host'], $parts['path'])
            || array_intersect(['user', 'pass', 'fragment'], array_keys($parts)) !== []
            || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower((string)$parts['host']);
        return $host === 'googleusercontent.com' || str_ends_with($host, '.googleusercontent.com');
    }

    public static function ensureDirectory(): string
    {
        $directory = rtrim(AVATAR_DIR, DIRECTORY_SEPARATOR);
        if ($directory === '' || is_link($directory)) {
            throw new RuntimeException('Stockage des photos de profil invalide.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Stockage des photos de profil indisponible.');
        }
        @chmod($directory, 0700);
        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved) || is_link($resolved)) {
            throw new RuntimeException('Stockage des photos de profil indisponible.');
        }
        return $resolved;
    }

    public static function path(string $filename): ?string
    {
        if (!self::validFilename($filename)) return null;
        $directory = realpath(rtrim(AVATAR_DIR, DIRECTORY_SEPARATOR));
        if ($directory === false || !is_dir($directory) || is_link($directory)) return null;
        return $directory . DIRECTORY_SEPARATOR . $filename;
    }

    public static function delete(string $filename): void
    {
        $path = self::path($filename);
        if ($path !== null && is_file($path) && !is_link($path) && !@unlink($path)) {
            error_log('CloudDrop avatar deletion failed.');
        }
    }

    /** Génère un avatar compact pour les interfaces où le pseudo est déjà visible. */
    public static function render(?string $filename, int $userId, string $pseudo, string $classes = 'avatar'): string
    {
        $safeClasses = htmlspecialchars($classes, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (self::validFilename($filename) && $userId > 0) {
            $src = '/php/avatar.php?u=' . rawurlencode((string)$userId)
                . '&amp;v=' . rawurlencode((string)$filename);
            return '<img class="' . $safeClasses . ' avatar-photo" src="' . $src . '" alt="">';
        }
        $initial = function_exists('mb_substr')
            ? mb_strtoupper(mb_substr($pseudo, 0, 1, 'UTF-8'), 'UTF-8')
            : strtoupper(substr($pseudo, 0, 1));
        return '<span class="' . $safeClasses . '">' . htmlspecialchars($initial, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
    }
}

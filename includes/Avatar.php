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

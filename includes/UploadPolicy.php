<?php
declare(strict_types=1);

/** Validation centralisée des noms, extensions et types MIME des fichiers reçus. */
final class UploadPolicy
{
    private const TEXT_EXTENSIONS = [
        'txt', 'csv', 'rtf', 'json', 'xml', 'html', 'css', 'js', 'py', 'java', 'c', 'cpp', 'h',
        'md', 'yaml', 'yml', 'toml', 'ini', 'log', 'sql', 'diff', 'patch',
    ];

    /** @var array<string,list<string>> */
    private const MIME_BY_EXTENSION = [
        'pdf' => ['application/pdf'],
        'rtf' => ['application/rtf', 'text/rtf'],
        'doc' => ['application/msword', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'odp' => ['application/vnd.oasis.opendocument.presentation', 'application/zip'],
        'epub' => ['application/epub+zip', 'application/zip'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'bmp' => ['image/bmp', 'image/x-ms-bmp'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'heic' => ['image/heic', 'image/heif'],
        'tif' => ['image/tiff'],
        'tiff' => ['image/tiff'],
        'svg' => ['image/svg+xml', 'application/xml', 'text/xml', 'text/plain'],
        'mp3' => ['audio/mpeg', 'audio/mp3', 'audio/x-mpeg'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'],
        'flac' => ['audio/flac', 'audio/x-flac'],
        'ogg' => ['audio/ogg', 'application/ogg', 'video/ogg'],
        'oga' => ['audio/ogg', 'application/ogg'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
        'aac' => ['audio/aac', 'audio/x-aac'],
        'opus' => ['audio/opus', 'audio/ogg', 'application/ogg'],
        'mp4' => ['video/mp4', 'application/mp4'],
        'm4v' => ['video/mp4', 'video/x-m4v'],
        '3gp' => ['video/3gpp', 'audio/3gpp'],
        'webm' => ['video/webm', 'audio/webm'],
        'avi' => ['video/x-msvideo', 'video/avi'],
        'mkv' => ['video/x-matroska'],
        'mov' => ['video/quicktime'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        'rar' => ['application/vnd.rar', 'application/x-rar-compressed'],
        '7z' => ['application/x-7z-compressed'],
        'tar' => ['application/x-tar', 'application/tar'],
        'tgz' => ['application/gzip', 'application/x-gzip'],
        'gz' => ['application/gzip', 'application/x-gzip'],
        'bz2' => ['application/x-bzip2', 'application/bzip2'],
        'xz' => ['application/x-xz', 'application/x-lzma'],
        'zst' => ['application/zstd', 'application/x-zstd'],
    ];

    private const DANGEROUS_MIMES = [
        'application/x-httpd-php', 'application/x-php', 'text/x-php',
        'application/x-executable', 'application/x-dosexec', 'application/x-msdownload',
        'application/vnd.microsoft.portable-executable', 'application/x-sh',
    ];

    public static function allowedExtensions(): array
    {
        $configured = defined('ALLOWED_EXTENSIONS') && is_array(ALLOWED_EXTENSIONS) ? ALLOWED_EXTENSIONS : [];
        $extra = defined('UPLOAD_EXTRA_EXTENSIONS') && is_array(UPLOAD_EXTRA_EXTENSIONS) ? UPLOAD_EXTRA_EXTENSIONS : [];
        $extensions = array_unique(array_map(
            static fn($value): string => strtolower((string)$value),
            array_merge($configured, $extra)
        ));
        return array_values(array_filter($extensions, static fn(string $ext): bool =>
            preg_match('/^[a-z0-9]{1,20}$/D', $ext) === 1
            && !in_array($ext, (defined('DANGEROUS_EXTENSIONS') ? DANGEROUS_EXTENSIONS : []), true)
        ));
    }

    public static function extensionAllowed(string $extension): bool
    {
        return $extension !== '' && in_array(strtolower($extension), self::allowedExtensions(), true);
    }

    public static function mimeAllowed(string $path, string $extension): bool
    {
        if (!is_file($path) || !class_exists('finfo')) return false;
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        return self::mimeMatchesExtension(is_string($mime) ? $mime : '', $extension);
    }

    /** Vérifie un échantillon de contenu afin de ne pas déchiffrer un fichier entier sur disque. */
    public static function mimeAllowedContent(string $content, string $extension): bool
    {
        if ($content === '' || !class_exists('finfo')) return false;
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->buffer($content);
        return self::mimeMatchesExtension(is_string($mime) ? $mime : '', $extension);
    }

    private static function mimeMatchesExtension(string $mime, string $extension): bool
    {
        if (!is_string($mime) || $mime === '') return false;
        $mime = strtolower(trim($mime));
        if (in_array($mime, self::DANGEROUS_MIMES, true)) return false;

        $extension = strtolower($extension);
        if (in_array($extension, self::TEXT_EXTENSIONS, true)) {
            return str_starts_with($mime, 'text/')
                || in_array($mime, [
                    'application/json', 'application/xml', 'application/javascript',
                    'text/javascript', 'application/sql', 'application/yaml',
                    'application/x-yaml', 'application/rtf',
                ], true);
        }
        if (isset(self::MIME_BY_EXTENSION[$extension])) {
            return in_array($mime, self::MIME_BY_EXTENSION[$extension], true);
        }
        return false;
    }
}

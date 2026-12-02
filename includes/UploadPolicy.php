<?php
declare(strict_types=1);

/** Validation centralisée des noms, extensions et types MIME des fichiers reçus. */
final class UploadPolicy
{
    /** Formats communs acceptés sans configuration supplémentaire. */
    private const DEFAULT_ALLOWED_EXTENSIONS = [
        'pdf', 'doc', 'docx', 'docm', 'xls', 'xlsx', 'xlsm', 'ppt', 'pptx', 'pptm', 'pps', 'ppsx',
        'txt', 'csv', 'rtf', 'md', 'odt', 'ods', 'odp', 'odg', 'epub', 'mobi',
        'jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp', 'avif', 'heic', 'heif', 'tif', 'tiff',
        'mp3', 'wav', 'flac', 'ogg', 'oga', 'm4a', 'aac', 'opus', 'aiff', 'aif', 'amr', 'wma',
        'mp4', 'm4v', '3gp', 'webm', 'avi', 'mkv', 'mov', 'mpeg', 'mpg', 'mts', 'ts', 'flv', 'wmv',
        'zip', 'rar', '7z', 'tar', 'tgz', 'gz', 'bz2', 'xz', 'zst', 'cab', 'iso', 'torrent',
        'json', 'xml', 'html', 'css', 'js', 'ts', 'py', 'java', 'c', 'cpp', 'cc', 'h', 'hpp', 'cs',
        'go', 'rs', 'rb', 'swift', 'kt', 'lua', 'r', 'dart', 'yaml', 'yml', 'toml', 'ini', 'cfg',
        'conf', 'log', 'sql', 'diff', 'patch', 'sqlite', 'db', 'parquet', 'ttf', 'otf', 'woff', 'woff2',
        // Ces formats sont uniquement diffusés comme pièces jointes, jamais prévisualisés.
        'exe', 'msi', 'msix', 'appx', 'apk', 'dmg', 'pkg', 'deb', 'rpm', 'appimage', 'jar', 'war', 'com', 'scr',
        'bat', 'cmd', 'sh', 'bash', 'zsh', 'fish', 'ps1', 'psm1', 'vbs', 'vbe', 'wsf', 'wsh',
    ];

    /** Ces extensions restent toujours interdites, même si le stockage est mal configuré. */
    private const SERVER_EXECUTABLE_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phtm', 'phar',
        'cgi', 'fcgi', 'shtml', 'shtm', 'asp', 'aspx', 'asa', 'cfm', 'cfml', 'jsp', 'jspx',
    ];

    /** Les exécutables clients sont sûrs côté serveur lorsqu'ils restent des pièces jointes. */
    private const DOWNLOAD_ONLY_EXTENSIONS = [
        'exe', 'bat', 'cmd', 'sh', 'bash', 'zsh', 'fish', 'com', 'msi', 'msix', 'appx', 'apk', 'dmg',
        'pkg', 'deb', 'rpm', 'appimage', 'jar', 'war', 'scr', 'vbs', 'vbe', 'wsf', 'wsh', 'ps1', 'psm1',
    ];

    private const TEXT_EXTENSIONS = [
        'txt', 'csv', 'rtf', 'json', 'xml', 'html', 'css', 'js', 'ts', 'py', 'java', 'c', 'cpp', 'cc', 'h', 'hpp',
        'cs', 'go', 'rs', 'rb', 'swift', 'kt', 'lua', 'r', 'dart', 'sh', 'bash', 'zsh', 'fish', 'bat', 'cmd',
        'ps1', 'psm1', 'vbs', 'vbe', 'wsf', 'wsh', 'md', 'yaml', 'yml', 'toml', 'ini', 'cfg', 'conf', 'log', 'sql', 'diff', 'patch',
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
        'docm' => ['application/vnd.ms-word.document.macroenabled.12', 'application/zip'],
        'xlsm' => ['application/vnd.ms-excel.sheet.macroenabled.12', 'application/zip'],
        'pptm' => ['application/vnd.ms-powerpoint.presentation.macroenabled.12', 'application/zip'],
        'pps' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage'],
        'ppsx' => ['application/vnd.openxmlformats-officedocument.presentationml.slideshow', 'application/zip'],
        'odg' => ['application/vnd.oasis.opendocument.graphics', 'application/zip'],
        'mobi' => ['application/x-mobipocket-ebook'],
        'heif' => ['image/heif', 'image/heic'],
        'aiff' => ['audio/aiff', 'audio/x-aiff'], 'aif' => ['audio/aiff', 'audio/x-aiff'],
        'amr' => ['audio/amr'], 'wma' => ['audio/x-ms-wma', 'audio/wma'],
        'mpeg' => ['video/mpeg'], 'mpg' => ['video/mpeg'], 'mts' => ['video/mp2t'], 'ts' => ['video/mp2t'],
        'flv' => ['video/x-flv'], 'wmv' => ['video/x-ms-wmv', 'video/wmv'],
        'cab' => ['application/vnd.ms-cab-compressed', 'application/x-cab'], 'iso' => ['application/x-iso9660-image'],
        'torrent' => ['application/x-bittorrent'],
        'sqlite' => ['application/vnd.sqlite3', 'application/x-sqlite3', 'application/octet-stream'],
        'db' => ['application/vnd.sqlite3', 'application/x-sqlite3', 'application/octet-stream'],
        'parquet' => ['application/vnd.apache.parquet', 'application/octet-stream'],
        'ttf' => ['font/ttf', 'application/x-font-ttf'], 'otf' => ['font/otf', 'application/x-font-opentype'],
        'woff' => ['font/woff', 'application/font-woff'], 'woff2' => ['font/woff2', 'application/font-woff2'],
        'exe' => ['application/vnd.microsoft.portable-executable', 'application/x-dosexec', 'application/x-msdownload', 'application/octet-stream'],
        'msi' => ['application/x-msi', 'application/x-ole-storage', 'application/octet-stream'],
        'msix' => ['application/zip'], 'appx' => ['application/zip'], 'apk' => ['application/zip'],
        'dmg' => ['application/x-apple-diskimage', 'application/octet-stream'], 'pkg' => ['application/x-xar', 'application/octet-stream'],
        'deb' => ['application/vnd.debian.binary-package', 'application/x-debian-package', 'application/octet-stream'],
        'rpm' => ['application/x-rpm', 'application/x-redhat-package-manager', 'application/octet-stream'],
        'appimage' => ['application/octet-stream', 'application/x-executable'],
        'jar' => ['application/java-archive', 'application/zip'], 'war' => ['application/java-archive', 'application/zip'],
        'com' => ['application/octet-stream', 'application/x-dosexec'], 'scr' => ['application/octet-stream', 'application/x-dosexec'],
    ];

    private const SERVER_EXECUTABLE_MIMES = [
        'application/x-httpd-php', 'application/x-php', 'text/x-php',
    ];

    /** @var array<string,string> Aperçus exclusivement sûrs et servis avec un type imposé. */
    private const PREVIEW_MIME_BY_EXTENSION = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'bmp' => 'image/bmp', 'webp' => 'image/webp',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'ogg' => 'video/ogg', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'flac' => 'audio/flac',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/plain; charset=utf-8', 'json' => 'text/plain; charset=utf-8',
        'xml' => 'text/plain; charset=utf-8', 'html' => 'text/plain; charset=utf-8', 'css' => 'text/plain; charset=utf-8',
        'js' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8',
    ];

    public static function allowedExtensions(): array
    {
        $configured = defined('ALLOWED_EXTENSIONS') && is_array(ALLOWED_EXTENSIONS) ? ALLOWED_EXTENSIONS : [];
        $extra = defined('UPLOAD_EXTRA_EXTENSIONS') && is_array(UPLOAD_EXTRA_EXTENSIONS) ? UPLOAD_EXTRA_EXTENSIONS : [];
        $extensions = array_unique(array_map(
            static fn($value): string => strtolower((string)$value),
            array_merge(self::DEFAULT_ALLOWED_EXTENSIONS, $configured, $extra)
        ));
        return array_values(array_filter($extensions, static fn(string $ext): bool =>
            preg_match('/^[a-z0-9]{1,20}$/D', $ext) === 1
            && !self::isForbiddenExtension($ext)
        ));
    }

    public static function extensionAllowed(string $extension): bool
    {
        $extension = strtolower($extension);
        return $extension !== '' && !self::isForbiddenExtension($extension)
            && in_array($extension, self::allowedExtensions(), true);
    }

    /** À appliquer aussi à chaque partie d'une double extension. */
    public static function isForbiddenExtension(string $extension): bool
    {
        $extension = strtolower(trim($extension));
        if ($extension === '') return false;
        if (in_array($extension, self::SERVER_EXECUTABLE_EXTENSIONS, true)) return true;
        $blocked = defined('UPLOAD_BLOCKED_EXTENSIONS') && is_array(UPLOAD_BLOCKED_EXTENSIONS) ? UPLOAD_BLOCKED_EXTENSIONS : [];
        // Compatibilité : les anciennes configurations refusaient aussi les exécutables clients.
        if (defined('DANGEROUS_EXTENSIONS') && is_array(DANGEROUS_EXTENSIONS)) {
            $blocked = array_merge($blocked, array_diff(DANGEROUS_EXTENSIONS, self::DOWNLOAD_ONLY_EXTENSIONS));
        }
        return in_array($extension, array_map(static fn($value): string => strtolower((string)$value), $blocked), true);
    }

    public static function previewMime(string $extension): ?string
    {
        return self::PREVIEW_MIME_BY_EXTENSION[strtolower($extension)] ?? null;
    }

    public static function isPreviewable(string $extension): bool
    {
        return self::previewMime($extension) !== null;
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
        if (self::isForbiddenExtension($extension) || !self::extensionAllowed($extension)) return false;
        if (!is_string($mime) || $mime === '') return false;
        $mime = strtolower(trim($mime));
        if (in_array($mime, self::SERVER_EXECUTABLE_MIMES, true)) return false;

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

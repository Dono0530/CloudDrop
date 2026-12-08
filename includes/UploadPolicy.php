<?php
declare(strict_types=1);

/** Nom, extension et MIME doivent tous être cohérents avant l'enregistrement. */
final class UploadPolicy
{
    /** Formats courants non exécutables acceptés par défaut. */
    private const DEFAULT_ALLOWED_EXTENSIONS = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pps', 'ppsx',
        'txt', 'csv', 'rtf', 'md', 'odt', 'ods', 'odp', 'odg', 'epub', 'mobi',
        'jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp', 'avif', 'heic', 'heif', 'tif', 'tiff',
        'mp3', 'wav', 'flac', 'ogg', 'oga', 'm4a', 'aac', 'opus', 'aiff', 'aif', 'amr', 'wma',
        'mp4', 'm4v', '3gp', 'webm', 'avi', 'mkv', 'mov', 'mpeg', 'mpg', 'mts', 'ts', 'flv', 'wmv',
        'zip', 'rar', '7z', 'tar', 'tgz', 'gz', 'bz2', 'xz', 'zst', 'cab', 'iso', 'torrent',
        'json', 'xml', 'html', 'css', 'java', 'c', 'cpp', 'cc', 'h', 'hpp', 'cs',
        'go', 'rs', 'swift', 'kt', 'yaml', 'yml', 'toml', 'ini', 'cfg',
        'conf', 'log', 'diff', 'patch', 'sqlite', 'db', 'parquet', 'ttf', 'otf', 'woff', 'woff2',
    ];

    /** Scripts, exécutables et noms de configuration web restent toujours refusés. */
    private const FORBIDDEN_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phtm', 'phar',
        'cgi', 'fcgi', 'shtml', 'shtm', 'asp', 'aspx', 'asa', 'cfm', 'cfml', 'jsp', 'jspx',
        'htaccess', 'exe', 'msi', 'msix', 'appx', 'apk', 'dmg', 'pkg', 'deb', 'rpm', 'appimage',
        'jar', 'war', 'com', 'scr', 'bat', 'cmd', 'sh', 'bash', 'zsh', 'fish', 'ps1', 'psm1',
        'vbs', 'vbe', 'wsf', 'wsh', 'dll', 'so', 'dylib', 'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx',
        'py', 'pyw', 'pyc', 'pyo', 'rb', 'rake', 'pl', 'pm', 'perl', 'lua', 'r', 'dart', 'sql',
        'docm', 'xlsm', 'pptm',
    ];

    private const TEXT_EXTENSIONS = [
        'txt', 'csv', 'rtf', 'json', 'xml', 'html', 'css', 'java', 'c', 'cpp', 'cc', 'h', 'hpp',
        'cs', 'go', 'rs', 'swift', 'kt', 'md', 'yaml', 'yml', 'toml', 'ini', 'cfg', 'conf',
        'log', 'diff', 'patch',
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
        'pps' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage'],
        'ppsx' => ['application/vnd.openxmlformats-officedocument.presentationml.slideshow', 'application/zip'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'odp' => ['application/vnd.oasis.opendocument.presentation', 'application/zip'],
        'odg' => ['application/vnd.oasis.opendocument.graphics', 'application/zip'],
        'epub' => ['application/epub+zip', 'application/zip'],
        'mobi' => ['application/x-mobipocket-ebook'],
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'gif' => ['image/gif'],
        'bmp' => ['image/bmp', 'image/x-ms-bmp'], 'svg' => ['image/svg+xml', 'application/xml', 'text/xml', 'text/plain'],
        'webp' => ['image/webp'], 'avif' => ['image/avif'], 'heic' => ['image/heic', 'image/heif'],
        'heif' => ['image/heif', 'image/heic'], 'tif' => ['image/tiff'], 'tiff' => ['image/tiff'],
        'mp3' => ['audio/mpeg', 'audio/mp3', 'audio/x-mpeg'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'],
        'flac' => ['audio/flac', 'audio/x-flac'], 'ogg' => ['audio/ogg', 'application/ogg', 'video/ogg'],
        'oga' => ['audio/ogg', 'application/ogg'], 'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
        'aac' => ['audio/aac', 'audio/x-aac'], 'opus' => ['audio/opus', 'audio/ogg', 'application/ogg'],
        'aiff' => ['audio/aiff', 'audio/x-aiff'], 'aif' => ['audio/aiff', 'audio/x-aiff'],
        'amr' => ['audio/amr'], 'wma' => ['audio/x-ms-wma', 'audio/wma'],
        'mp4' => ['video/mp4', 'application/mp4'], 'm4v' => ['video/mp4', 'video/x-m4v'],
        '3gp' => ['video/3gpp', 'audio/3gpp'], 'webm' => ['video/webm', 'audio/webm'],
        'avi' => ['video/x-msvideo', 'video/avi'], 'mkv' => ['video/x-matroska'], 'mov' => ['video/quicktime'],
        'mpeg' => ['video/mpeg'], 'mpg' => ['video/mpeg'], 'mts' => ['video/mp2t'], 'ts' => ['video/mp2t'],
        'flv' => ['video/x-flv'], 'wmv' => ['video/x-ms-wmv', 'video/wmv'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        // libmagic older than 5.46 reports RAR archives as application/x-rar.
        'rar' => ['application/vnd.rar', 'application/x-rar-compressed', 'application/x-rar'],
        '7z' => ['application/x-7z-compressed'],
        'tar' => ['application/x-tar', 'application/tar'], 'tgz' => ['application/gzip', 'application/x-gzip'],
        'gz' => ['application/gzip', 'application/x-gzip'], 'bz2' => ['application/x-bzip2', 'application/bzip2'],
        'xz' => ['application/x-xz', 'application/x-lzma'], 'zst' => ['application/zstd', 'application/x-zstd'],
        'cab' => ['application/vnd.ms-cab-compressed', 'application/x-cab'], 'iso' => ['application/x-iso9660-image'],
        'torrent' => ['application/x-bittorrent'],
        'sqlite' => ['application/vnd.sqlite3', 'application/x-sqlite3', 'application/octet-stream'],
        'db' => ['application/vnd.sqlite3', 'application/x-sqlite3', 'application/octet-stream'],
        'parquet' => ['application/vnd.apache.parquet', 'application/octet-stream'],
        'ttf' => ['font/ttf', 'application/x-font-ttf'], 'otf' => ['font/otf', 'application/x-font-opentype'],
        'woff' => ['font/woff', 'application/font-woff'], 'woff2' => ['font/woff2', 'application/font-woff2'],
    ];

    private const SERVER_EXECUTABLE_MIMES = [
        'application/x-httpd-php', 'application/x-php', 'text/x-php',
        'application/vnd.microsoft.portable-executable', 'application/x-dosexec', 'application/x-msdownload',
        'application/x-executable', 'application/x-sharedlib', 'application/x-object',
        'application/x-sh', 'application/x-shellscript', 'text/x-shellscript', 'text/x-sh',
        'application/x-csh', 'text/x-csh', 'application/x-powershell', 'text/x-powershell',
        'application/x-bat', 'text/x-msdos-batch',
        'application/javascript', 'application/x-javascript', 'text/javascript',
        'application/ecmascript', 'text/ecmascript', 'application/sql',
    ];

    /** @var array<string,string> Types sûrs utilisés uniquement pour les aperçus. */
    private const PREVIEW_MIME_BY_EXTENSION = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'bmp' => 'image/bmp', 'webp' => 'image/webp', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
        'ogg' => 'video/ogg', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'flac' => 'audio/flac',
        'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/plain; charset=utf-8',
        'json' => 'text/plain; charset=utf-8', 'xml' => 'text/plain; charset=utf-8', 'html' => 'text/plain; charset=utf-8',
        'css' => 'text/plain; charset=utf-8', 'js' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8',
    ];

    /** @return list<string> */
    public static function allowedExtensions(): array
    {
        $configured = defined('ALLOWED_EXTENSIONS') && is_array(ALLOWED_EXTENSIONS) ? ALLOWED_EXTENSIONS : [];
        $extra = defined('UPLOAD_EXTRA_EXTENSIONS') && is_array(UPLOAD_EXTRA_EXTENSIONS) ? UPLOAD_EXTRA_EXTENSIONS : [];
        $extensions = array_unique(array_map(
            static fn($value): string => strtolower((string)$value),
            array_merge(self::DEFAULT_ALLOWED_EXTENSIONS, $configured, $extra)
        ));
        return array_values(array_filter($extensions, static fn(string $ext): bool =>
            preg_match('/^[a-z0-9]{1,20}$/D', $ext) === 1 && !self::isForbiddenExtension($ext)
        ));
    }

    public static function extensionAllowed(string $extension): bool
    {
        $extension = strtolower($extension);
        return $extension !== '' && !self::isForbiddenExtension($extension)
            && in_array($extension, self::allowedExtensions(), true);
    }

    /** Refuse les suffixes dangereux même s'ils sont masqués par une double extension. */
    public static function isForbiddenExtension(string $extension): bool
    {
        $extension = strtolower(trim($extension));
        if (in_array($extension, self::FORBIDDEN_EXTENSIONS, true)) return true;
        $blocked = defined('UPLOAD_BLOCKED_EXTENSIONS') && is_array(UPLOAD_BLOCKED_EXTENSIONS) ? UPLOAD_BLOCKED_EXTENSIONS : [];
        $dangerous = defined('DANGEROUS_EXTENSIONS') && is_array(DANGEROUS_EXTENSIONS) ? DANGEROUS_EXTENSIONS : [];
        $blocked = array_map(static fn($value): string => strtolower((string)$value), array_merge($blocked, $dangerous));
        return $extension !== '' && in_array($extension, $blocked, true);
    }

    /** @return array{extension:string}|null */
    public static function validateName(string $name): ?array
    {
        $name = basename(str_replace('\\', '/', $name));
        if ($name === '' || $name === '.' || $name === '..' || str_starts_with($name, '.')) return null;
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        foreach (array_slice(explode('.', strtolower($name)), 1) as $segment) {
            if (self::isForbiddenExtension($segment)) return null;
        }
        return self::extensionAllowed($extension) ? ['extension' => $extension] : null;
    }

    public static function previewMime(string $extension): ?string
    {
        return self::PREVIEW_MIME_BY_EXTENSION[strtolower($extension)] ?? null;
    }

    public static function isPreviewable(string $extension): bool
    {
        return self::previewMime($extension) !== null;
    }

    public static function detectMime(string $path): ?string
    {
        if (!is_file($path) || is_link($path) || filesize($path) < 1 || !class_exists('finfo')) return null;
        try {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        } catch (Throwable) {
            return null;
        }
        return is_string($mime) && preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~iD', $mime)
            ? strtolower($mime) : null;
    }

    /** Retourne le MIME détecté seulement si le nom et le contenu concordent. */
    public static function validatedMime(string $path, string $extension): ?string
    {
        $mime = self::detectMime($path);
        return $mime !== null && self::mimeMatchesExtension($mime, $extension) ? $mime : null;
    }

    public static function mimeAllowed(string $path, string $extension): bool
    {
        return self::validatedMime($path, $extension) !== null;
    }

    /** Indique si un chunk suffit déjà à refuser le contenu; octet-stream est différé. */
    public static function earlyMimeStatus(string $path, string $extension): string
    {
        $mime = self::detectMime($path);
        if ($mime === null || $mime === 'application/octet-stream') return 'unknown';
        return self::mimeMatchesExtension($mime, $extension) ? 'allowed' : 'rejected';
    }

    public static function earlyMimeStatusContent(string $content, string $extension): string
    {
        if ($content === '' || !class_exists('finfo')) return 'unknown';
        try {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);
        } catch (Throwable) {
            return 'unknown';
        }
        if (!is_string($mime) || $mime === '' || strtolower($mime) === 'application/octet-stream') return 'unknown';
        return self::mimeMatchesExtension(strtolower($mime), $extension) ? 'allowed' : 'rejected';
    }

    /** Compatibilité avec les anciens appels qui ne disposent que d'un échantillon. */
    public static function mimeAllowedContent(string $content, string $extension): bool
    {
        if ($content === '' || !class_exists('finfo')) return false;
        try {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);
        } catch (Throwable) {
            return false;
        }
        return is_string($mime) && self::mimeMatchesExtension(strtolower($mime), $extension);
    }

    private static function mimeMatchesExtension(string $mime, string $extension): bool
    {
        $extension = strtolower($extension);
        $mime = strtolower(trim($mime));
        if (!self::extensionAllowed($extension) || $mime === '' || in_array($mime, self::SERVER_EXECUTABLE_MIMES, true)) return false;
        if (in_array($extension, self::TEXT_EXTENSIONS, true)) {
            return (str_starts_with($mime, 'text/') && !str_contains($mime, 'php'))
                || in_array($mime, [
                    'application/json', 'application/xml',
                    'application/yaml', 'application/x-yaml', 'application/rtf',
                ], true);
        }
        return isset(self::MIME_BY_EXTENSION[$extension]) && in_array($mime, self::MIME_BY_EXTENSION[$extension], true);
    }
}

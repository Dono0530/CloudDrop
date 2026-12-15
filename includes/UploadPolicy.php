<?php
declare(strict_types=1);

/** Upload names are metadata; file content is always treated as an opaque blob. */
final class UploadPolicy
{
    /** @var array<string,array{mime:string,accepted:list<string>}> */
    private const PREVIEW_TYPES = [
        'jpg' => ['mime' => 'image/jpeg', 'accepted' => ['image/jpeg']],
        'jpeg' => ['mime' => 'image/jpeg', 'accepted' => ['image/jpeg']],
        'png' => ['mime' => 'image/png', 'accepted' => ['image/png']],
        'gif' => ['mime' => 'image/gif', 'accepted' => ['image/gif']],
        'webp' => ['mime' => 'image/webp', 'accepted' => ['image/webp']],
        'avif' => ['mime' => 'image/avif', 'accepted' => ['image/avif']],
        'bmp' => ['mime' => 'image/bmp', 'accepted' => ['image/bmp', 'image/x-ms-bmp']],
        'pdf' => ['mime' => 'application/pdf', 'accepted' => ['application/pdf']],
        'mp3' => ['mime' => 'audio/mpeg', 'accepted' => ['audio/mpeg', 'audio/mp3', 'audio/x-mpeg']],
        'wav' => ['mime' => 'audio/wav', 'accepted' => ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave']],
        'flac' => ['mime' => 'audio/flac', 'accepted' => ['audio/flac', 'audio/x-flac']],
        'ogg' => ['mime' => 'audio/ogg', 'accepted' => ['audio/ogg']],
        'oga' => ['mime' => 'audio/ogg', 'accepted' => ['audio/ogg']],
        'm4a' => ['mime' => 'audio/mp4', 'accepted' => ['audio/mp4', 'audio/x-m4a']],
        'aac' => ['mime' => 'audio/aac', 'accepted' => ['audio/aac', 'audio/x-aac']],
        'opus' => ['mime' => 'audio/ogg', 'accepted' => ['audio/opus', 'audio/ogg']],
        'aiff' => ['mime' => 'audio/aiff', 'accepted' => ['audio/aiff', 'audio/x-aiff']],
        'aif' => ['mime' => 'audio/aiff', 'accepted' => ['audio/aiff', 'audio/x-aiff']],
        'amr' => ['mime' => 'audio/amr', 'accepted' => ['audio/amr']],
        'wma' => ['mime' => 'audio/x-ms-wma', 'accepted' => ['audio/x-ms-wma', 'audio/wma']],
        'mp4' => ['mime' => 'video/mp4', 'accepted' => ['video/mp4', 'application/mp4']],
        'm4v' => ['mime' => 'video/mp4', 'accepted' => ['video/mp4', 'video/x-m4v']],
        '3gp' => ['mime' => 'video/3gpp', 'accepted' => ['video/3gpp']],
        'webm' => ['mime' => 'video/webm', 'accepted' => ['video/webm']],
        'avi' => ['mime' => 'video/x-msvideo', 'accepted' => ['video/x-msvideo', 'video/avi']],
        'mkv' => ['mime' => 'video/x-matroska', 'accepted' => ['video/x-matroska']],
        'mov' => ['mime' => 'video/quicktime', 'accepted' => ['video/quicktime']],
        'mpeg' => ['mime' => 'video/mpeg', 'accepted' => ['video/mpeg']],
        'mpg' => ['mime' => 'video/mpeg', 'accepted' => ['video/mpeg']],
        'mts' => ['mime' => 'video/mp2t', 'accepted' => ['video/mp2t']],
        'ts' => ['mime' => 'video/mp2t', 'accepted' => ['video/mp2t']],
        'flv' => ['mime' => 'video/x-flv', 'accepted' => ['video/x-flv']],
        'wmv' => ['mime' => 'video/x-ms-wmv', 'accepted' => ['video/x-ms-wmv', 'video/wmv']],
        'txt' => ['mime' => 'text/plain; charset=utf-8', 'accepted' => ['text/plain']],
        'csv' => ['mime' => 'text/plain; charset=utf-8', 'accepted' => ['text/plain', 'text/csv']],
        'md' => ['mime' => 'text/plain; charset=utf-8', 'accepted' => ['text/plain']],
        'log' => ['mime' => 'text/plain; charset=utf-8', 'accepted' => ['text/plain']],
    ];

    /** Suffixes that merit a recipient warning even when the magic bytes look harmless. */
    private const ELEVATED_EXTENSIONS = [
        'exe', 'msi', 'msix', 'appx', 'msu', 'msp', 'apk', 'aab', 'ipa', 'app', 'dmg', 'pkg', 'deb', 'rpm', 'appimage', 'run', 'bin',
        'jar', 'war', 'ear', 'com', 'scr', 'dll', 'so', 'dylib', 'sys', 'drv', 'ocx', 'elf',
        'bat', 'cmd', 'sh', 'bash', 'zsh', 'fish', 'ps1', 'psm1', 'vbs', 'vbe', 'wsf', 'wsh', 'hta',
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phtm', 'phar', 'cgi', 'fcgi',
        'asp', 'aspx', 'jsp', 'jspx', 'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'py', 'pyw', 'pyc',
        'pyo', 'rb', 'rake', 'pl', 'pm', 'perl', 'lua', 'r', 'dart', 'sql', 'reg', 'desktop', 'lnk',
        'url', 'webloc', 'scf', 'doc', 'dot', 'xls', 'xlt', 'xla', 'xll', 'xlsb', 'xlam', 'ppt', 'pot', 'pps', 'ppa', 'ppam',
        'docm', 'xlsm', 'pptm', 'dotm', 'xltm', 'potm',
        'zip', 'rar', '7z', 'tar', 'tgz', 'gz', 'bz2', 'xz', 'zst', 'lz', 'lz4', 'br', 'cab', 'iso',
        'arj', 'ace', 'lzh', 'z', 'torrent', 'whl', 'egg', 'xpi', 'crx', 'vsix', 'wasm', 'swf', 'img', 'vhd', 'vhdx',
        'html', 'htm', 'xhtml', 'svg', 'svgz', 'xml', 'xsl', 'xslt',
        'mht', 'mhtml', 'hta', 'htaccess',
    ];

    private const ELEVATED_MIMES = [
        'application/x-httpd-php', 'application/x-php', 'text/x-php',
        'application/vnd.microsoft.portable-executable', 'application/x-dosexec', 'application/x-msdownload', 'application/x-msi', 'application/x-apple-diskimage',
        'application/x-executable', 'application/x-sharedlib', 'application/x-object', 'application/x-mach-binary',
        'application/x-sh', 'application/x-shellscript', 'text/x-shellscript', 'text/x-sh', 'application/x-csh',
        'text/x-csh', 'application/x-powershell', 'text/x-powershell', 'application/x-bat', 'text/x-msdos-batch',
        'application/javascript', 'application/x-javascript', 'text/javascript', 'application/ecmascript',
        'text/ecmascript', 'application/sql', 'application/java-archive', 'application/vnd.android.package-archive',
        'application/x-iso9660-image', 'application/vnd.rar', 'application/x-rar-compressed', 'application/x-rar',
        'application/zip', 'application/x-zip-compressed', 'application/x-7z-compressed', 'application/x-tar',
        'application/tar', 'application/gzip', 'application/x-gzip', 'application/x-bzip2', 'application/bzip2',
        'application/x-xz', 'application/x-lzma', 'application/zstd', 'application/x-zstd',
        'application/vnd.ms-cab-compressed', 'application/x-cab', 'application/x-bittorrent',
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/xml', 'text/xml',
        'application/msword', 'application/vnd.ms-office', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.ms-excel.sheet.binary.macroEnabled.12',
        'application/vnd.ms-word.document.macroEnabled.12',
        'application/vnd.ms-excel.sheet.macroEnabled.12',
        'application/vnd.ms-powerpoint.presentation.macroEnabled.12',
    ];

    /** @return array{name:string,extension:string}|null */
    public static function validateName(string $name): ?array
    {
        if ($name === '' || !preg_match('//u', $name)) return null;
        if (basename($name) !== $name || str_contains($name, '/') || str_contains($name, '\\')) return null;
        if (preg_match('/[\x00-\x1F\x7F-\x9F]/u', $name)
            || preg_match('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{206F}]/u', $name)) {
            return null;
        }

        if (class_exists('Normalizer')) {
            $normalized = \Normalizer::normalize($name, \Normalizer::FORM_C);
            if (!is_string($normalized)) return null;
            $name = $normalized;
        } elseif (preg_match('/[^\x00-\x7F]/', $name)) {
            // NFC cannot be guaranteed without PHP's intl extension.
            return null;
        }

        if (strlen($name) > 255 || $name === '.' || $name === '..') return null;
        $extension = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
        // The database field is deliberately bounded; classification uses the
        // original name and therefore never relies on this display hint.
        if (!preg_match('/^[a-z0-9]{1,20}$/D', $extension)) $extension = '';
        return ['name' => $name, 'extension' => $extension];
    }

    public static function detectMime(string $path): ?string
    {
        if (!is_file($path) || is_link($path) || !class_exists('finfo')) return null;
        try {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        } catch (Throwable) {
            return null;
        }
        return self::normalizeMime($mime);
    }

    public static function detectMimeContent(string $content): ?string
    {
        if ($content === '' || !class_exists('finfo')) return null;
        try {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);
        } catch (Throwable) {
            return null;
        }
        return self::normalizeMime($mime);
    }

    public static function riskLevel(string $name, ?string $mime): string
    {
        $extension = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
        $mime = strtolower(trim((string)$mime));
        $nameExtensions = array_map('strtolower', array_slice(explode('.', basename($name)), 1));
        if (in_array($extension, self::ELEVATED_EXTENSIONS, true)
            || array_intersect($nameExtensions, self::ELEVATED_EXTENSIONS) !== []
            || in_array($mime, self::ELEVATED_MIMES, true)
            || (str_starts_with($mime, 'application/x-') && preg_match('/(?:executable|shell|script|archive|compressed|disk-image|msi)/', $mime))) {
            return 'elevated';
        }
        return 'normal';
    }

    public static function previewMime(string $extension, ?string $detectedMime = null): ?string
    {
        $type = self::PREVIEW_TYPES[strtolower($extension)] ?? null;
        $detectedMime = strtolower(trim((string)$detectedMime));
        if ($type === null || $detectedMime === '' || !in_array($detectedMime, $type['accepted'], true)) return null;
        return $type['mime'];
    }

    public static function isPreviewable(string $extension, ?string $detectedMime = null): bool
    {
        return self::previewMime($extension, $detectedMime) !== null;
    }

    private static function normalizeMime(mixed $mime): ?string
    {
        return is_string($mime)
            && preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~iD', $mime)
            ? strtolower($mime) : null;
    }
}

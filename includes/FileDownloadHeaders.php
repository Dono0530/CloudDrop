<?php
declare(strict_types=1);

/** Headers that force opaque user content to remain a same-origin download. */
final class FileDownloadHeaders
{
    public static function send(string $name): void
    {
        $name = preg_replace('/[\x00-\x1F\x7F-\x9F\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{206F}\/\\"]+/u', '', $name) ?? '';
        if ($name === '' || !preg_match('//u', $name)) $name = 'download';
        $name = function_exists('mb_strcut') ? mb_strcut($name, 0, 255, 'UTF-8') : substr($name, 0, 255);
        if ($name === '' || !preg_match('//u', $name)) $name = 'download';
        $asciiName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?: 'download';

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8' . "''" . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'");
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Cache-Control: private, no-store');
    }
}

<?php
declare(strict_types=1);

final class WindowsRelease
{
    public static function current(string $directory = '/mnt/clouddrop_data/windows'): ?array
    {
        $metadata = @file_get_contents($directory . '/windows.json', false, null, 0, 4096);
        $release = json_decode($metadata ?: '', true);
        if (!is_array($release) || !is_string($release['version'] ?? null)
            || !is_string($release['sha256'] ?? null) || !is_int($release['size'] ?? null)
            || $release['size'] < 1 || !preg_match('/^\d+\.\d+\.\d+$/D', $release['version'] ?? '')
            || !preg_match('/^[a-f0-9]{64}$/D', $release['sha256'] ?? '')) {
            return null;
        }
        $path = $directory . '/CloudDrop-' . $release['version'] . '.exe';
        if (!is_file($path) || !is_readable($path) || is_link($path) || filesize($path) !== ($release['size'] ?? null)) {
            return null;
        }
        return ['release'=>$release,'path'=>$path,'metadata'=>$metadata];
    }
}

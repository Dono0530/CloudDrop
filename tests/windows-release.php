<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../includes/WindowsRelease.php';

$dir = sys_get_temp_dir().'/cd-release-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
$exe = $dir.'/CloudDrop-1.1.0.exe';
$json = $dir.'/windows.json';
try {
    $release = ['version'=>'1.1.0', 'sha256'=>hash('sha256','demo'), 'size'=>4];
    file_put_contents($json, json_encode($release));
    if (WindowsRelease::current($dir)) throw new RuntimeException('Missing package');
    file_put_contents($exe, 'dem');
    if (WindowsRelease::current($dir)) throw new RuntimeException('Incomplete package');
    file_put_contents($exe, 'demo');
    clearstatcache();
    if (WindowsRelease::current($dir)['release'] !== $release) throw new RuntimeException('Valid package');
    file_put_contents($json, '{"version":[]}');
    if (WindowsRelease::current($dir)) throw new RuntimeException('Malformed metadata');
    echo "Windows release OK\n";
} finally {
    if (is_file($exe)) unlink($exe);
    if (is_file($json)) unlink($json);
    rmdir($dir);
}

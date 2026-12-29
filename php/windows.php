<?php
declare(strict_types=1);
// This public route only serves the published Windows build, never user uploads.
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$directory = '/mnt/clouddrop_data/windows';
$metadata = @file_get_contents($directory . '/windows.json', false, null, 0, 4096);
$release = json_decode($metadata ?: '', true);
if (!is_array($release) || !preg_match('/^\d+\.\d+\.\d+$/D', $release['version'] ?? '')
    || !preg_match('/^[a-f0-9]{64}$/D', $release['sha256'] ?? '')) {
    http_response_code(503);
    exit;
}
$path = $directory . '/CloudDrop-' . $release['version'] . '.exe';
if (!is_file($path) || !is_readable($path) || is_link($path) || filesize($path) !== ($release['size'] ?? null)) {
    http_response_code(503);
    exit;
}
if (isset($_GET['manifest'])) {
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] === 'GET') echo $metadata;
    exit;
}
if (isset($_GET['v']) && $_GET['v'] !== $release['version']) {
    http_response_code(409);
    exit;
}
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="CloudDrop-Setup.exe"');
header('Content-Length: ' . $release['size']);
header('X-CloudDrop-SHA256: ' . $release['sha256']);
if ($_SERVER['REQUEST_METHOD'] === 'GET') readfile($path);

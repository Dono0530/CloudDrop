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
require_once __DIR__.'/../includes/WindowsRelease.php';
$published = WindowsRelease::current();
if (!$published) {
    http_response_code(503);
    exit;
}
['release'=>$release,'path'=>$path,'metadata'=>$metadata]=$published;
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

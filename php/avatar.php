<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/Avatar.php';

if (!Auth::isLoggedIn()) {
    http_response_code(401);
    exit;
}

$requestedUserId = filter_var($_GET['u'] ?? $_SESSION['user_id'], FILTER_VALIDATE_INT);
if ($requestedUserId === false || $requestedUserId < 1) {
    http_response_code(404);
    exit;
}

$user = Database::getInstance()->fetchOne(
    'SELECT avatar_filename FROM users WHERE id = ?',
    [$requestedUserId]
);
$filename = is_array($user) ? ($user['avatar_filename'] ?? null) : null;
if (!is_string($filename) || !Avatar::validFilename($filename)) {
    http_response_code(404);
    exit;
}

$path = Avatar::path($filename);
if ($path === null || !is_file($path) || is_link($path)) {
    http_response_code(404);
    exit;
}

$mime = match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
    'jpg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
    default => null,
};
if ($mime === null) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; sandbox");
readfile($path);

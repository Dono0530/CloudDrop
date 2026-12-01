<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$fm = new FileManager();
$fileId = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
$fileName = is_string($_GET['file'] ?? null) ? $_GET['file'] : '';
if ($fileId !== false && $fileId > 0) {
    $file = $fm->getFileById($fileId);
} elseif ($fileName !== '') {
    $file = $fm->getFileByFilename($fileName);
} else {
    render_error_page(400);
}

if (!$file || !$fm->canAccessFile(
    $file,
    Auth::isLoggedIn() ? (int)$_SESSION['user_id'] : null,
    Auth::isAdmin()
)) {
    render_error_page(404);
}

$uploadDirectory = realpath(UPLOAD_DIR);
$safeFileName = basename((string)$file['filename']);
if ($uploadDirectory === false || $safeFileName === '' || $safeFileName === '.' || $safeFileName === '..') {
    render_error_page(404);
}
$uploadDirectory .= DIRECTORY_SEPARATOR;
$filePath = $uploadDirectory . $safeFileName;
$realPath = realpath($filePath);
if ($realPath === false || !is_file($realPath) || strpos($realPath, $uploadDirectory) !== 0) {
    render_error_page(404);
}

$extension = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
if (in_array($extension, DANGEROUS_EXTENSIONS, true)) render_error_page(403);
$fileSize = filesize($realPath);
if ($fileSize === false) render_error_page(500);

$start = 0;
$end = max(0, $fileSize - 1);
$rangeHeader = trim((string)($_SERVER['HTTP_RANGE'] ?? ''));
if ($rangeHeader !== '') {
    if (!preg_match('/^bytes=(\\d*)-(\\d*)$/D', $rangeHeader, $matches)
        || ($matches[1] === '' && $matches[2] === '')) {
        http_response_code(416);
        header('Content-Range: bytes */' . $fileSize);
        exit;
    }
    if ($matches[1] === '') {
        $suffixLength = (int)$matches[2];
        if ($suffixLength <= 0 || $fileSize === 0) {
            http_response_code(416);
            header('Content-Range: bytes */' . $fileSize);
            exit;
        }
        $start = max(0, $fileSize - $suffixLength);
        $end = $fileSize - 1;
    } else {
        $start = (int)$matches[1];
        $end = $matches[2] === '' ? $fileSize - 1 : min((int)$matches[2], $fileSize - 1);
    }
    if ($fileSize === 0 || $start >= $fileSize || $end < $start) {
        http_response_code(416);
        header('Content-Range: bytes */' . $fileSize);
        exit;
    }
    $status = 206;
    http_response_code($status);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
}

$displayName = str_replace(["\\r", "\\n", "\\0"], '', (string)($file['original_name'] ?? basename($realPath)));
$asciiFileName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $displayName) ?: 'download';
$length = $fileSize === 0 ? 0 : $end - $start + 1;
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $asciiFileName . '"; filename*=UTF-8' . "''" . rawurlencode($displayName));
header('Content-Length: ' . $length);
header('Accept-Ranges: bytes');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
$handle = fopen($realPath, 'rb');
if ($handle === false) render_error_page(500);
if ($start > 0 && fseek($handle, $start) !== 0) {
    fclose($handle);
    render_error_page(500);
}
$remaining = $length;
while ($remaining > 0 && !feof($handle)) {
    $chunk = fread($handle, min(8192, $remaining));
    if ($chunk === false || $chunk === '') break;
    echo $chunk;
    $remaining -= strlen($chunk);
    flush();
}
fclose($handle);
exit;

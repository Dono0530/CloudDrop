<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/FileStream.php';
require_once __DIR__ . '/../includes/UploadPolicy.php';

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
    Auth::isLoggedIn() ? (int)$_SESSION['user_id'] : null
)) {
    render_error_page(404);
}

$extension = strtolower((string)$file['file_extension']);
if (UploadPolicy::isForbiddenExtension($extension)) render_error_page(403);
try {
    $realPath = FileStream::resolvePath($file);
    $fileSize = FileStream::plainSize($file, $realPath);
} catch (Throwable) {
    render_error_page(404);
}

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
$storedMime = is_string($file['mime_type'] ?? null) && preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~iD', $file['mime_type'])
    ? $file['mime_type'] : 'application/octet-stream';
header('Content-Type: ' . $storedMime);
header('Content-Disposition: attachment; filename="' . $asciiFileName . '"; filename*=UTF-8' . "''" . rawurlencode($displayName));
header('Content-Length: ' . $length);
header('Accept-Ranges: bytes');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
try {
    $output = fopen('php://output', 'wb');
    if ($output === false) throw new RuntimeException('Sortie HTTP inaccessible.');
    FileStream::streamRange($file, $realPath, $start, $end, $output);
    fclose($output);
} catch (Throwable $e) {
    error_log('CloudDrop encrypted download failed: ' . $e->getMessage());
}
exit;

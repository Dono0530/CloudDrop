<?php
/**
 * Sert le flux d’aperçu après vérification des droits d’accès.
 */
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
Auth::requireLogin();

$fileId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($fileId === false || $fileId <= 0) render_error_page(404);

$fm = new FileManager();
$file = $fm->getFileById($fileId);
if (!$file || !$fm->canAccessFile($file, (int)$_SESSION['user_id'])) {
    render_error_page(404);
}

try {
    $filePath = FileStream::resolvePath($file);
    $size = FileStream::plainSize($file, $filePath);
} catch (Throwable) {
    render_error_page(404);
}

$extension = strtolower((string)$file['file_extension']);
$mime = UploadPolicy::previewMime($extension, (string)($file['mime_type'] ?? ''));
if ($mime === null) render_error_page(403);

header('Content-Type: ' . $mime);
header('Content-Disposition: inline');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'; object-src 'none'; frame-ancestors 'self'");
header('X-Frame-Options: SAMEORIGIN');
header('Cross-Origin-Resource-Policy: same-origin');
header('Accept-Ranges: bytes');

$start = 0;
$end = max(0, $size - 1);
$status = 200;
$rangeHeader = trim((string)($_SERVER['HTTP_RANGE'] ?? ''));

if ($rangeHeader !== '') {
    if (!preg_match('/^bytes=(\\d*)-(\\d*)$/D', $rangeHeader, $matches)
        || ($matches[1] === '' && $matches[2] === '')) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }

    if ($matches[1] === '') {
        $suffixLength = (int)$matches[2];
        if ($suffixLength <= 0 || $size === 0) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $start = max(0, $size - $suffixLength);
        $end = $size - 1;
    } else {
        $start = (int)$matches[1];
        $end = $matches[2] === '' ? $size - 1 : min((int)$matches[2], $size - 1);
    }

    if ($size === 0 || $start >= $size || $end < $start) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
    $status = 206;
    http_response_code($status);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}

$length = $size === 0 ? 0 : ($end - $start + 1);
header('Content-Length: ' . $length);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;

try {
    $output = fopen('php://output', 'wb');
    if ($output === false) throw new RuntimeException('Sortie HTTP inaccessible.');
    FileStream::streamRange($file, $filePath, $start, $end, $output);
    fclose($output);
} catch (Throwable $e) {
    error_log('CloudDrop encrypted preview failed: ' . $e->getMessage());
}
exit;

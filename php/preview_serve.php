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
header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'; object-src 'none'; frame-ancestors 'self'");
header('Cross-Origin-Resource-Policy: same-origin');
FileStream::send($file, $filePath, HttpByteRange::fromRequest($size));
exit;

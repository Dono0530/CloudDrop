<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/FileStream.php';
require_once __DIR__ . '/../includes/FileDownloadHeaders.php';
require_once __DIR__ . '/../includes/DownloadConfirmation.php';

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

$downloadUserId = Auth::isLoggedIn() ? (int)$_SESSION['user_id'] : 0;
if (($file['risk_level'] ?? 'normal') === 'elevated' && (int)$file['user_id'] !== $downloadUserId) {
    $confirmation = is_string($_GET['confirm'] ?? null) ? $_GET['confirm'] : '';
    $scope = (string)(int)$file['id'];
    if (!DownloadConfirmation::valid($confirmation, 'file', $scope)) {
        header('Location: /php/confirm_download.php?id=' . (int)$file['id'], true, 303);
        exit;
    }
}

$extension = strtolower((string)$file['file_extension']);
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

$length = $fileSize === 0 ? 0 : $end - $start + 1;
FileDownloadHeaders::send((string)($file['original_name'] ?? basename($realPath)));
header('Content-Length: ' . $length);
header('Accept-Ranges: bytes');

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

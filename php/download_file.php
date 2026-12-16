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

try {
    $realPath = FileStream::resolvePath($file);
    $fileSize = FileStream::plainSize($file, $realPath);
} catch (Throwable) {
    render_error_page(404);
}

$range = HttpByteRange::fromRequest($fileSize);
FileDownloadHeaders::send((string)($file['original_name'] ?? basename($realPath)));
FileStream::send($file, $realPath, $range);
exit;

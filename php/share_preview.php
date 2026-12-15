<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/FileStream.php';
require_once __DIR__ . '/../includes/UploadPolicy.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
if (!preg_match('/^[a-f0-9]{64}$/i', $token)) render_error_page(404);

$fm = new FileManager();
$share = $fm->getShareByToken($token);
if (!$share) render_error_page(404);
if (SiteControl::settings()['block_elevated_share_links'] === '1' && ($share['risk_level'] ?? 'normal') === 'elevated') render_error_page(404);
if (!empty($share['password_hash'])
    && (int)($_SESSION['share_link_access'][(int)$share['id']] ?? 0) <= time()) {
    render_error_page(403);
}

$extension = strtolower((string)$share['file_extension']);
$mime = UploadPolicy::previewMime($extension, (string)($share['mime_type'] ?? ''));
if ($mime === null) render_error_page(403);

try {
    $filePath = FileStream::resolvePath($share);
    $size = FileStream::plainSize($share, $filePath);
} catch (Throwable) {
    render_error_page(404);
}
$fm->recordSharePreview((int)$share['id'], clouddrop_client_ip(), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));

header('Content-Type: ' . $mime);
header('Content-Disposition: inline');
header('Content-Length: ' . $size);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
// Les aperçus accessibles par jeton restent dans la même origine : le sandbox
// empêche qu'un moteur de rendu de document ne puisse exécuter du contenu actif.
header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'; object-src 'none'; frame-ancestors 'self'");
header('X-Frame-Options: SAMEORIGIN');
header('Cross-Origin-Resource-Policy: same-origin');
header('Accept-Ranges: bytes');

if (isset($_SERVER['HTTP_RANGE'])) {
    if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $matches)
        || ($matches[1] === '' && $matches[2] === '')) {
        http_response_code(416);
        exit;
    }
    if ($matches[1] === '') {
        $suffixLength = (int)$matches[2];
        if ($suffixLength <= 0) { http_response_code(416); exit; }
        $start = max(0, $size - $suffixLength);
        $end = $size - 1;
    } else {
        $start = (int)$matches[1];
        $end = $matches[2] === '' ? $size - 1 : min((int)$matches[2], $size - 1);
    }
    if ($start >= $size || $end < $start) { http_response_code(416); exit; }

    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    header('Content-Length: ' . ($end - $start + 1));
    $output = fopen('php://output', 'wb');
    if ($output === false) render_error_page(500);
    FileStream::streamRange($share, $filePath, $start, $end, $output);
    fclose($output);
} else {
    $output = fopen('php://output', 'wb');
    if ($output === false) render_error_page(500);
    FileStream::streamRange($share, $filePath, 0, $size - 1, $output);
    fclose($output);
}
exit;

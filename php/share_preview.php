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
if (!ShareAccess::allowed($share) || ($share['download_limit'] !== null
    && (int)$share['download_count'] >= (int)$share['download_limit'])) {
    render_error_page(403);
}

ShareAccess::requireNotice($share);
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
header('Cache-Control: private, no-store');
// Les aperçus accessibles par jeton restent dans la même origine : le sandbox
// empêche qu'un moteur de rendu de document ne puisse exécuter du contenu actif.
header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'; object-src 'none'; frame-ancestors 'self'");
header('Cross-Origin-Resource-Policy: same-origin');
FileStream::send($share, $filePath, HttpByteRange::fromRequest($size));
exit;

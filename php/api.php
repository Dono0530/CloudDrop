<?php
declare(strict_types=1);
// A browser session never authenticates the API.
$_COOKIE = [];
require_once __DIR__ . '/../config/init.php';
session_write_close();
header_remove('Set-Cookie');
header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=utf-8');

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? array_change_key_case(getallheaders())['authorization'] ?? '';
if (!preg_match('/^Bearer (cd_[0-9a-f]{64})$/iD', $auth, $match)) {
    JsonResponse::error('Clé Bearer requise', 401);
}
$db = Database::getInstance();
$verified = Mailer::enabled() ? " AND ((u.email IS NOT NULL AND u.email_verified_at IS NOT NULL)
    OR EXISTS (SELECT 1 FROM oauth_accounts a WHERE a.user_id=u.id AND a.provider='google'
    AND a.email_verified=1 AND a.email<>''))" : '';
$key = $db->fetchOne('SELECT k.id,k.user_id,k.scope FROM api_keys k JOIN users u ON u.id=k.user_id
    WHERE k.digest=? AND k.expires_at>NOW() AND k.session_version=u.session_version
    AND (u.is_banned=0 OR u.banned_until<=NOW())'.$verified, [hash('sha256', $match[1])]);
if (!$key) JsonResponse::error('Clé invalide ou expirée', 401);
$uid = (int)$key['user_id'];
$method = $_SERVER['REQUEST_METHOD'];
$status = isset($_GET['transfer']);
if (!in_array($method, ['POST','GET','HEAD'], true) || ($status && $method !== 'GET')) {
    JsonResponse::error('Méthode non autorisée', 405);
}
$operation = ($status || $method === 'POST') ? 'upload' : 'download';
if (!in_array($key['scope'], [$operation, 'both'], true)) JsonResponse::error('Droit insuffisant', 403);
$settings = SiteControl::settings();
if ($settings['maintenance_mode'] === '1' || $settings[$operation.'s_disabled'] === '1') {
    JsonResponse::error('Service suspendu', 503);
}
$db->execute('UPDATE api_keys SET last_used=NOW() WHERE id=? AND (last_used IS NULL OR last_used<NOW()-INTERVAL 1 MINUTE)', [$key['id']]);
if ($operation === 'upload') {
    // Namespace transfers per key. No web login or session privileges.
    $transfer = $status ? $_GET['transfer'] : ($_SERVER['HTTP_X_TRANSFER_ID'] ?? '');
    if (!is_string($transfer) || !preg_match('/^[a-f0-9]{32,64}$/D', $transfer)) {
        JsonResponse::error('Identifiant de transfert requis (32 à 64 caractères hexadécimaux)', 400);
    }
    define('API_UPLOAD_USER', $uid);
    $apiTransfer = hash('sha256', 'api:'.$key['id'].':'.$transfer);
    if ($status) {
        require __DIR__.'/upload_progress.php';
        exit;
    }
    $size = filter_var($_SERVER['HTTP_X_FILE_SIZE'] ?? $_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
    if (!$size || $size < 1 || $size > MAX_FILE_SIZE) JsonResponse::error('Taille invalide', 400);
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > CHUNK_SIZE) JsonResponse::error('Maximum 8 Mio par bloc', 413);
    $_SERVER['HTTP_X_FILE_ID'] = $apiTransfer;
    $_SERVER['HTTP_X_FOLDER_ID'] = '0';
    $_SERVER['HTTP_X_FILE_SIZE'] = (string)$size;
    $_SERVER['HTTP_X_TOTAL_CHUNKS'] = (string)ceil($size / CHUNK_SIZE);
    $_SERVER['HTTP_X_CHUNK_INDEX'] ??= '0';
    if (!isset($_SERVER['HTTP_X_CHUNK_SHA256'])) {
        $_SERVER['HTTP_X_CHUNK_SHA256'] = hash('sha256', file_get_contents('php://input', false, null, 0, CHUNK_SIZE+1));
    }
    require __DIR__.'/upload_chunk.php';
    exit;
}
$fm = new FileManager();
if (!isset($_GET['id'])) {
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT);
    if ($offset === false || $offset < 0) JsonResponse::error('Décalage invalide', 400);
    $files = $fm->getFiles(['user_id'=>$uid, 'limit'=>100, 'offset'=>$offset]);
    JsonResponse::success(['files'=>array_map(static fn($f)=>[
        'id'=>(int)$f['id'], 'name'=>$f['original_name'], 'size'=>(int)$f['file_size']
    ], $files)]);
}
$id = filter_var($_GET['id'], FILTER_VALIDATE_INT);
$file = $id > 0 ? $fm->getFileById($id) : null;
if (!$file || (int)$file['user_id'] !== $uid) JsonResponse::error('Fichier introuvable', 404);
try {
    $path = FileStream::resolvePath($file);
    $range = HttpByteRange::fromRequest(FileStream::plainSize($file, $path));
} catch (Throwable) {
    JsonResponse::error('Fichier indisponible', 404);
}
FileDownloadHeaders::send($file['original_name']);
FileStream::send($file, $path, $range);

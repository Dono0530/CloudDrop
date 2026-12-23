<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/UploadStorage.php';
require_once __DIR__ . '/../includes/UploadFinalizer.php';

if (!defined('API_UPLOAD_USER')) {
    if (!Auth::isLoggedIn()) JsonResponse::error('Connexion requise', 401);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        JsonResponse::error('Méthode non autorisée', 405);
    }
    if (!Auth::validateCsrf((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) JsonResponse::error('Jeton de sécurité invalide', 403);
    try {
        $input = json_decode((string)file_get_contents('php://input', false, null, 0, 2048), true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        JsonResponse::error('Identifiant de transfert invalide', 400);
    }
    $fileId = strtolower((string)(is_array($input) ? ($input['file_id'] ?? '') : ''));
} else {
    $fileId = $apiTransfer;
}
if (!preg_match('/^[a-f0-9]{32,64}$/D', $fileId)) JsonResponse::error('Identifiant de transfert invalide', 400);

$userId = defined('API_UPLOAD_USER') ? API_UPLOAD_USER : (int)$_SESSION['user_id'];
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
try {
    $paths = UploadStorage::paths($userId, $fileId);
} catch (Throwable) {
    JsonResponse::error('Transfert introuvable', 404);
}
if (is_file($paths['done'])) {
    $done = UploadStorage::readJson($paths['done']);
    if (is_array($done) && is_array($done['response'] ?? null)) {
        JsonResponse::success(['state' => 'complete', 'complete' => true, 'response' => $done['response'], 'progress' => 100]);
    }
}
$meta = UploadStorage::readJson($paths['meta']);
if (!is_array($meta)) JsonResponse::error('Transfert introuvable', 404);
if (($meta['state'] ?? '') === 'failed' && UploadFinalizer::recoverFailed($userId, $fileId)) {
    $meta = UploadStorage::readJson($paths['meta']) ?? $meta;
}
if (in_array((string)($meta['state'] ?? ''), ['queued', 'assembling', 'encrypting', 'retry_wait'], true)) {
    $fileSize = filter_var($meta['transfer']['file_size'] ?? null, FILTER_VALIDATE_INT);
    if ($fileSize !== false && $fileSize !== null && $fileSize > 0) {
        try {
            UploadFinalizer::dispatch($userId, $fileId, (int)$fileSize);
        } catch (Throwable $e) {
            UploadFinalizer::defer($userId, $fileId, $e->getMessage());
        }
        if (is_file($paths['done'])) {
            $done = UploadStorage::readJson($paths['done']);
            if (is_array($done) && is_array($done['response'] ?? null)) {
                JsonResponse::success(['state' => 'complete', 'complete' => true, 'response' => $done['response'], 'progress' => 100]);
            }
        }
        $meta = UploadStorage::readJson($paths['meta']) ?? $meta;
    }
}
if (is_file($paths['cancel']) || ($meta['state'] ?? '') === 'cancelled') {
    JsonResponse::success(['state' => 'cancelled', 'complete' => false, 'progress' => 0]);
}
$totalChunks = max(1, (int)($meta['transfer']['total_chunks'] ?? 1));
$progressChunks = max(0, min($totalChunks, (int)($meta['progress_chunks'] ?? 0)));
$state = (string)($meta['state'] ?? 'receiving');
$progress = is_numeric($meta['progress_percent'] ?? null) ? max(0, min(99, (float)$meta['progress_percent'])) : 0;
JsonResponse::success([
    'state' => $state,
    'phase' => (string)($meta['phase'] ?? $state),
    'complete' => false,
    'error' => is_string($meta['error'] ?? null) ? $meta['error'] : null,
    'progress_chunks' => $progressChunks,
    'total_chunks' => $totalChunks,
    'progress' => $progress,
    'updated_at' => (int)($meta['updated_at'] ?? 0),
    'retry_after' => (int)($meta['retry_after'] ?? 0),
    'attempt_count' => max(0, (int)($meta['attempt_count'] ?? 0)),
]);

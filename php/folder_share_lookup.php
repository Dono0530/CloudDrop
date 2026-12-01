<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';

if (!Auth::isLoggedIn()) JsonResponse::error('Connexion requise.', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    JsonResponse::error('Méthode non autorisée.', 405);
}
if (!Auth::validateCsrf((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) JsonResponse::error('Jeton de sécurité invalide.', 403);
$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload)) JsonResponse::error('Données invalides.', 400);
$folderId = filter_var($payload['folder_id'] ?? null, FILTER_VALIDATE_INT);
$query = trim((string)($payload['q'] ?? ''));
if ($folderId === false || $folderId < 1 || strlen($query) > 100) JsonResponse::error('Dossier ou recherche invalide.', 400);
$window = $_SESSION['folder_share_lookup_window'] ?? ['started' => time(), 'count' => 0];
if (time() - (int)$window['started'] >= 60) $window = ['started' => time(), 'count' => 0];
$queryLength = function_exists('mb_strlen') ? mb_strlen($query, 'UTF-8') : strlen($query);
if ((int)$window['count'] >= 60) JsonResponse::error('Trop de requêtes. Réessayez dans une minute.', 429);
$window['count']++;
$_SESSION['folder_share_lookup_window'] = $window;
try {
    $fm = new FileManager();
    $actorId = (int)$_SESSION['user_id'];
    $admin = Auth::isAdmin();
    $shares = $fm->getFolderSharesForFolder($folderId, $actorId, $admin);
    $results = $queryLength >= 2 ? $fm->searchFolderShareCandidates($folderId, $actorId, $query, $admin) : [];
    JsonResponse::success(['shares' => $shares, 'results' => $results]);
} catch (PDOException $e) {
    error_log('CloudDrop folder share lookup failed: ' . $e->getMessage());
    JsonResponse::error('La recherche de partages est indisponible.', 500);
} catch (Throwable $e) {
    $status = $e->getMessage() === 'Dossier introuvable.' ? 404 : 400;
    JsonResponse::error($e->getMessage(), $status);
}

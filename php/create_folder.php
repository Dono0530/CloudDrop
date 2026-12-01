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
if (!Auth::validateCsrf((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    JsonResponse::error('Jeton de sécurité invalide. Rechargez la page.', 403);
}
$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload)) JsonResponse::error('Données invalides.', 400);
$name = trim((string)($payload['name'] ?? ''));
$parentId = filter_var($payload['parent_id'] ?? 0, FILTER_VALIDATE_INT);
if ($parentId === false || $parentId < 0) JsonResponse::error('Dossier parent invalide.', 400);
try {
    $manager = new FileManager();
    $folderId = $manager->createFolder($name, (int)$_SESSION['user_id'], $parentId, Auth::isAdmin());
    JsonResponse::success(['folder' => ['id' => $folderId, 'name' => $name, 'parent_id' => $parentId]], 201);
} catch (PDOException $e) {
    error_log('CloudDrop folder creation failed: ' . $e->getMessage());
    JsonResponse::error('La création du dossier a échoué.', 500);
} catch (Throwable $e) {
    JsonResponse::error($e->getMessage(), 400);
}

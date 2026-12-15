<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$requestMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!GoogleOAuth::isConfigured()) {
    if ($requestMethod === 'POST' && Auth::isLoggedIn()) {
        Ui::setFlash('error', 'La connexion Google n’est pas encore configurée sur le serveur.');
        header('Location: /php/profile.php');
    } else {
        $_SESSION['google_auth_error'] = 'La connexion Google n’est pas encore configurée sur le serveur.';
        header('Location: /auth/login.php');
    }
    exit;
}

try {
    if ($requestMethod === 'POST') {
        if (($_POST['mode'] ?? '') !== 'link') render_error_page(400);
        Auth::requireLogin();
        if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) render_error_page(403);
        $password = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        if (!Auth::verifyCurrentPassword($password)) {
            Ui::setFlash('error', Auth::isSensitivePasswordRateLimited()
                ? 'Trop de tentatives. Réessayez plus tard.'
                : 'Mot de passe actuel incorrect.');
            header('Location: /php/profile.php');
            exit;
        }
        $authorizationUrl = GoogleOAuth::authorizationUrl('link', (int)$_SESSION['user_id']);
    } elseif ($requestMethod === 'GET') {
        if (($_GET['mode'] ?? 'login') !== 'login') render_error_page(400);
        if (Auth::isLoggedIn()) {
            header('Location: /index.php');
            exit;
        }
        $authorizationUrl = GoogleOAuth::authorizationUrl('login');
    } else {
        header('Allow: GET, POST');
        render_error_page(405);
    }

    if ($requestMethod === 'POST') {
        GoogleOAuth::redirectToAuthorization($authorizationUrl);
    }

    header('Location: ' . $authorizationUrl, true, 302);
    exit;
} catch (Throwable $exception) {
    error_log('CloudDrop Google OAuth start failed: ' . $exception->getMessage());
    if ($requestMethod === 'POST' && Auth::isLoggedIn()) {
        Ui::setFlash('error', 'Impossible de démarrer la liaison Google. Réessayez.');
        header('Location: /php/profile.php');
    } else {
        $_SESSION['google_auth_error'] = 'Impossible de démarrer la connexion Google. Réessayez.';
        header('Location: /auth/login.php');
    }
    exit;
}

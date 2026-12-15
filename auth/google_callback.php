<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$mode = 'login';
try {
    $context = GoogleOAuth::consumeCallback();
    $mode = $context['mode'];
    if ($mode === 'link') {
        $userId = (int)$context['user_id'];
        if (!Auth::isLoggedIn() || (int)$_SESSION['user_id'] !== $userId) {
            throw new RuntimeException('La session CloudDrop a changé pendant la liaison Google.');
        }
        $ban = SiteControl::isUserBanned($userId);
        if ($ban !== null) throw new RuntimeException('Ce compte CloudDrop est suspendu.');
        $claims = GoogleOAuth::exchangeAndVerify($context);
        GoogleOAuth::linkAccount($userId, $claims);
        Auth::refreshSession();
        Ui::setFlash('success', 'Votre compte Google est maintenant lié à CloudDrop.');
        header('Location: /php/profile.php');
        exit;
    }

    if (Auth::isLoggedIn()) throw new RuntimeException('Une autre session CloudDrop est déjà ouverte.');
    $claims = GoogleOAuth::exchangeAndVerify($context);
    $user = GoogleOAuth::findOrCreateUser($claims);
    $ban = SiteControl::isUserBanned((int)$user['id']);
    if ($ban !== null) throw new RuntimeException('Ce compte CloudDrop est suspendu.');
    Auth::establishSession($user);
    header('Location: /index.php');
    exit;
} catch (Throwable $exception) {
    error_log('CloudDrop Google OAuth callback failed: ' . $exception->getMessage());
    if ($mode === 'link' && Auth::isLoggedIn()) {
        Ui::setFlash('error', 'Impossible de lier ce compte Google. Vérifiez qu’il n’est pas déjà associé.');
        header('Location: /php/profile.php');
    } else {
        $_SESSION['google_auth_error'] = 'La connexion Google a échoué ou a été annulée. Réessayez.';
        header('Location: /auth/login.php');
    }
    exit;
}

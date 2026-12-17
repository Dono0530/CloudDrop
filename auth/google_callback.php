<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$mode = GoogleOAuth::pendingCallbackMode() ?? 'login';
try {
    $context = GoogleOAuth::consumeCallback();
    $mode = $context['mode'];
    if ($mode === 'password') {
        $userId = (int)$context['user_id'];
        if (!Auth::isLoggedIn() || (int)$_SESSION['user_id'] !== $userId) {
            throw new RuntimeException('La session CloudDrop a changé pendant la création du mot de passe.');
        }
        if (SiteControl::isUserBanned($userId) !== null) throw new RuntimeException('Ce compte CloudDrop est suspendu.');
        $claims = GoogleOAuth::exchangeAndVerify($context);
        if (!GoogleOAuth::identityBelongsToUser($userId, $claims)) {
            throw new RuntimeException('Le compte Google confirmé ne correspond pas au compte lié.');
        }
        $passwordHash = $context['password_hash'] ?? null;
        if (!is_string($passwordHash)) throw new RuntimeException('La confirmation du mot de passe a expiré. Recommencez.');
        GoogleOAuth::enablePasswordAuth($userId, $claims, $passwordHash);
        $_SESSION['session_version'] = (int)($_SESSION['session_version'] ?? 0) + 1;
        Auth::refreshSession();
        AccountMail::notify($userId, 'Mot de passe créé', 'Un mot de passe CloudDrop a été créé pour votre compte. Si vous n’êtes pas à l’origine de cette action, contactez le support.');
        Ui::setFlash('success', 'Mot de passe CloudDrop créé. Vous pouvez maintenant dissocier Google si vous le souhaitez.');
        header('Location: /php/profile.php');
        exit;
    }

    if ($mode === 'delete') {
        $userId = (int)$context['user_id'];
        if (!Auth::isLoggedIn() || (int)$_SESSION['user_id'] !== $userId) {
            throw new RuntimeException('La session CloudDrop a changé pendant la confirmation de suppression.');
        }
        if (SiteControl::isUserBanned($userId) !== null) throw new RuntimeException('Ce compte CloudDrop est suspendu.');
        $claims = GoogleOAuth::exchangeAndVerify($context);
        if (!GoogleOAuth::identityBelongsToUser($userId, $claims)) {
            throw new RuntimeException('Le compte Google confirmé ne correspond pas à ce compte CloudDrop.');
        }
        AccountDeletion::delete($userId);
        Auth::logoutAfterAccountDeletion();
        Ui::setFlash('success', 'Votre compte CloudDrop et les données associées ont été supprimés.');
        header('Location: /auth/login.php');
        exit;
    }

    if ($mode === 'link') {
        $userId = (int)$context['user_id'];
        if (!Auth::isLoggedIn() || (int)$_SESSION['user_id'] !== $userId) {
            throw new RuntimeException('La session CloudDrop a changé pendant la liaison Google.');
        }
        $ban = SiteControl::isUserBanned($userId);
        if ($ban !== null) throw new RuntimeException('Ce compte CloudDrop est suspendu.');
        $claims = GoogleOAuth::exchangeAndVerify($context);
        GoogleOAuth::linkAccount($userId, $claims);
        $_SESSION['session_version'] = (int)($_SESSION['session_version'] ?? 0) + 1;
        Auth::refreshSession();
        AccountMail::notify($userId, 'Compte Google lié', 'Un compte Google a été associé à votre compte CloudDrop. Si vous n’êtes pas à l’origine de cette action, contactez le support.');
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
    if ($exception instanceof DomainException && in_array($mode, ['link', 'login'], true)) {
        Ui::setFlash('error', $exception->getMessage());
        header('Location: ' . (Auth::isLoggedIn() ? '/php/profile.php' : '/auth/login.php'));
        exit;
    }
    if ($mode === 'password' && Auth::isLoggedIn()) {
        Ui::setFlash('error', 'La confirmation Google a échoué. Aucun mot de passe n’a été créé; recommencez depuis le profil.');
        header('Location: /php/profile.php');
    } elseif ($mode === 'delete' && Auth::isLoggedIn()) {
        $failure = strtolower($exception->getMessage());
        if (str_contains($failure, 'ne correspond pas')) {
            $message = 'Choisissez le même compte Google que celui lié à CloudDrop. Votre compte n’a pas été supprimé.';
        } elseif (str_contains($failure, 'transfert est en cours')) {
            $message = $exception->getMessage();
        } elseif (str_contains($failure, 'super-administrateur principal est protégé')) {
            $message = 'Le compte super-administrateur principal ne peut pas être supprimé.';
        } elseif (str_contains($failure, 'annulée ou refusée')) {
            $message = 'La confirmation Google a été annulée. Votre compte n’a pas été supprimé.';
        } elseif (str_contains($failure, 'session clouddrop a changé')) {
            $message = 'Votre session CloudDrop a changé pendant la confirmation. Rechargez le profil et recommencez.';
        } else {
            $message = 'CloudDrop n’a pas pu terminer la suppression après le retour de Google. Votre compte est conservé; réessayez depuis le profil.';
        }
        Ui::setFlash('error', $message);
        header('Location: /php/profile.php');
    } elseif ($mode === 'link' && Auth::isLoggedIn()) {
        $failure = strtolower($exception->getMessage());
        if (str_contains($failure, 'déjà lié à un autre compte')) {
            $message = 'Ce compte Google est déjà associé à un autre compte CloudDrop.';
        } elseif (str_contains($failure, 'un autre compte google est déjà lié')) {
            $message = 'Un autre compte Google est déjà lié à votre compte CloudDrop.';
        } elseif (str_contains($failure, 'session clouddrop a changé')) {
            $message = 'Votre session CloudDrop a changé pendant la liaison. Rechargez le profil et recommencez.';
        } else {
            $message = 'La liaison Google a échoué. Vérifiez le mot de passe CloudDrop et sélectionnez le compte Google souhaité.';
        }
        Ui::setFlash('error', $message);
        header('Location: /php/profile.php');
    } elseif (Auth::isLoggedIn()) {
        Ui::setFlash('error', 'Le retour de Google n’a pas pu être vérifié. Aucune action n’a été effectuée. Recommencez depuis votre profil.');
        header('Location: /php/profile.php');
    } else {
        $_SESSION['google_auth_error'] = 'La connexion Google a échoué ou a été annulée. Réessayez.';
        header('Location: /auth/login.php');
    }
    exit;
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireLogin();
require_once __DIR__.'/../includes/SyncManager.php';

require_once __DIR__ . '/../includes/Avatar.php';
require_once __DIR__ . '/../includes/FileManager.php';

/** Redirige après une action de profil pour éviter la soumission répétée au rechargement. */
function profile_redirect(string $type, string $message): never
{
    Ui::setFlash($type, $message);
    header('Location: /profil');
    exit;
}

/** Journalise l'action sans inclure de donnée personnelle ou de secret. */
function profile_log(Database $db, int $userId, string $action, string $details): void
{
    try {
        $db->execute(
            "INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())",
            [$userId, $action, $details, clouddrop_client_ip()]
        );
    } catch (Throwable $exception) {
        error_log('CloudDrop profile activity logging failed: ' . $exception->getMessage());
    }
}

$userId = (int)$_SESSION['user_id'];
$db = Database::getInstance();
$user = Auth::getUser();
$googleAccount = GoogleOAuth::linkedAccount($userId);
$mailAccount = Mailer::enabled() ? $db->fetchOne('SELECT email, email_verified_at FROM users WHERE id = ?', [$userId]) : null;
$pendingMail = Mailer::enabled() ? $db->fetchOne("SELECT email FROM email_tokens WHERE user_id = ? AND purpose = 'verify' AND expires_at > NOW() AND session_version = ?", [$userId, (int)$_SESSION['session_version']]) : null;
if ($user === null) {
    Auth::logout();
    header('Location: /connexion');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) {
        profile_redirect('error', 'Jeton de sécurité invalide. Rechargez la page.');
    }

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'revoke_device') {
        $deviceId = filter_var($_POST['device_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$deviceId || $deviceId < 1) profile_redirect('error', 'Appareil invalide.');
        $db->execute('DELETE FROM sync_devices WHERE user_id=? AND id=?', [$userId, $deviceId]);
        profile_redirect('success', 'Accès révoqué. Les fichiers locaux restent sur le PC.');
    }
    if ($action === 'verify_email' && Mailer::enabled()) {
        $email = AccountMail::normalize($_POST['email'] ?? null);
        if ($email === null) profile_redirect('error', 'Adresse e-mail invalide.');
        if (!empty($mailAccount['email_verified_at']) && AccountMail::normalize($mailAccount['email']) === $email) {
            profile_redirect('error', 'Cette adresse est déjà vérifiée. Saisissez une autre adresse pour la remplacer.');
        }
        if (!empty($user['password_auth_enabled'])) {
            $password = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
            if (!Auth::verifyCurrentPassword($password)) profile_redirect('error', 'Mot de passe incorrect ou trop de tentatives.');
        } elseif ($googleAccount === null || empty($googleAccount['email_verified']) || AccountMail::normalize($googleAccount['email']) !== $email) {
            profile_redirect('error', 'Utilisez l’adresse vérifiée de votre compte Google lié.');
        }
        try {
            if (AccountMail::requestVerification($userId, $email, (int)($_SESSION['session_version'] ?? 0))) profile_redirect('success', 'Ouvrez le lien envoyé à la nouvelle adresse pour confirmer le changement.');
        } catch (DomainException $e) {
            profile_redirect('error', $e->getMessage());
        } catch (Throwable $e) {
            error_log('CloudDrop: demande de vérification indisponible.');
        }
        profile_redirect('error', 'Impossible d’envoyer un lien maintenant. Réessayez plus tard.');
    }
    if ($action === 'save_appearance') {
        $style = $_POST['ui_style'] ?? '';
        if (!in_array($style, ['liquid', 'graphite', 'minimal'], true)) {
            profile_redirect('error', 'Style inconnu.');
        }
        $db->execute('UPDATE users SET ui_style = ? WHERE id = ?', [$style, $userId]);
        Ui::setFlash('success', 'Apparence enregistrée.');
        header('Location: /profil#appearance');
        exit;
    }
    if ($action === 'delete_account') {
        if (($user['role'] ?? '') === 'super_admin' || (int)$user['id'] === SUPER_ADMIN_ID) {
            profile_redirect('error', 'Le compte super-administrateur principal est protégé.');
        }
        $confirmation = is_string($_POST['confirmation'] ?? null) ? trim($_POST['confirmation']) : '';
        if (!hash_equals(AccountDeletion::CONFIRMATION_PHRASE, strtoupper($confirmation))) {
            profile_redirect('error', 'Saisissez la phrase « SUPPRIMER MON COMPTE » pour confirmer.');
        }

        if (empty($user['password_auth_enabled'])) {
            if ($googleAccount === null || !GoogleOAuth::isConfigured()) {
                profile_redirect('error', 'Reconnectez un compte Google à CloudDrop avant de supprimer ce compte.');
            }
            try {
                $authorizationUrl = GoogleOAuth::authorizationUrl('delete', $userId);
                GoogleOAuth::redirectToAuthorization($authorizationUrl);
            } catch (Throwable) {
                profile_redirect('error', 'Impossible de lancer la confirmation Google. Réessayez.');
            }
        }

        $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        if (!Auth::verifyCurrentPassword($currentPassword)) {
            profile_redirect('error', Auth::isSensitivePasswordRateLimited()
                ? 'Trop de tentatives de confirmation. Réessayez plus tard.'
                : 'Mot de passe actuel incorrect.');
        }

        try {
            AccountDeletion::delete($userId);
        } catch (Throwable $exception) {
            error_log('CloudDrop self-service account deletion failed.');
            $message = str_contains(strtolower($exception->getMessage()), 'transfert est en cours')
                ? $exception->getMessage()
                : 'La suppression a échoué. Votre compte est conservé; réessayez plus tard.';
            profile_redirect('error', $message);
        }

        Auth::logoutAfterAccountDeletion();
        Ui::setFlash('success', 'Votre compte CloudDrop et les données associées ont été supprimés.');
        header('Location: /connexion');
        exit;
    }

    if ($action === 'update_profile') {
        $newPseudo = is_string($_POST['new_pseudo'] ?? null) ? trim($_POST['new_pseudo']) : '';
        $isRootAccount = ($user['role'] ?? '') === 'super_admin'
            || (int)$user['id'] === SUPER_ADMIN_ID;
        if ($isRootAccount && strcasecmp($newPseudo, 'Dono0530') !== 0) {
            profile_redirect('error', 'Le pseudo du superadmin ne peut pas être modifié.');
        }
        if (!$isRootAccount && strcasecmp($newPseudo, 'Dono0530') === 0) {
            profile_redirect('error', 'Ce pseudo est réservé.');
        }
        if (strlen($newPseudo) < 3 || strlen($newPseudo) > 30) {
            profile_redirect('error', 'Le pseudo doit faire entre 3 et 30 caractères.');
        }
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $newPseudo)) {
            profile_redirect('error', 'Le pseudo ne peut contenir que des lettres de A à Z sans accent, des chiffres, des tirets (-) et des tirets bas (_).');
        }
        $exists = $db->fetchOne('SELECT id FROM users WHERE pseudo = ? AND id != ?', [$newPseudo, $userId]);
        if ($exists !== null) profile_redirect('error', 'Ce pseudo est déjà pris.');

        if ($newPseudo !== (string)$user['pseudo']) {
            $db->execute('UPDATE users SET pseudo = ? WHERE id = ?', [$newPseudo, $userId]);
            $_SESSION['username'] = $newPseudo;
            profile_log($db, $userId, 'profile', 'Profil mis à jour');
        }
        profile_redirect('success', 'Informations du profil enregistrées.');
    }

    if ($action === 'start_google_password_setup') {
        if (!empty($user['password_auth_enabled'])) {
            profile_redirect('error', 'Un mot de passe CloudDrop est déjà actif.');
        }
        if ($googleAccount === null || !GoogleOAuth::isConfigured()) {
            profile_redirect('error', 'Un compte Google lié et la configuration Google sont nécessaires.');
        }

        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirmation = is_string($_POST['confirm_new_password'] ?? null) ? $_POST['confirm_new_password'] : '';
        $passwordLength = function_exists('mb_strlen') ? mb_strlen($newPassword, 'UTF-8') : strlen($newPassword);
        if ($passwordLength < 12) profile_redirect('error', 'Le nouveau mot de passe doit faire au moins 12 caractères.');
        if (strlen($newPassword) > 72) profile_redirect('error', 'Le mot de passe ne peut pas dépasser 72 octets.');
        if (!hash_equals($newPassword, $confirmation)) profile_redirect('error', 'Les nouveaux mots de passe ne correspondent pas.');

        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT, ['cost' => BCRYPT_COST]);
        if (!is_string($passwordHash)) profile_redirect('error', 'Impossible de préparer le mot de passe. Réessayez.');
        try {
            $authorizationUrl = GoogleOAuth::authorizationUrl('password', $userId, $passwordHash);
            GoogleOAuth::redirectToAuthorization($authorizationUrl);
        } catch (Throwable) {
            profile_redirect('error', 'Impossible de lancer la confirmation Google. Réessayez.');
        }
    }

    if ($action === 'unlink_google') {
        if (empty($user['password_auth_enabled'])) {
            profile_redirect('error', 'Créez d’abord un mot de passe CloudDrop avant de dissocier Google.');
        }
        if ($googleAccount === null) profile_redirect('error', 'Aucun compte Google n’est lié.');

        $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        if (!Auth::verifyCurrentPassword($currentPassword)) {
            profile_redirect('error', Auth::isSensitivePasswordRateLimited()
                ? 'Trop de tentatives. Réessayez plus tard.'
                : 'Mot de passe CloudDrop incorrect.');
        }
        try {
            GoogleOAuth::unlinkAccount($userId);
            $_SESSION['session_version'] = (int)($_SESSION['session_version'] ?? 0) + 1;
            Auth::refreshSession();
        } catch (DomainException $exception) {
            profile_redirect('error', $exception->getMessage());
        } catch (Throwable $exception) {
            error_log('CloudDrop Google unlink failed: ' . $exception->getMessage());
            profile_redirect('error', 'Impossible de dissocier Google. Votre mot de passe CloudDrop reste actif; réessayez.');
        }
        AccountMail::notify($userId, 'Compte Google dissocié', 'Le compte Google lié à votre compte CloudDrop a été dissocié. Si vous n’êtes pas à l’origine de cette action, contactez le support.');
        profile_redirect('success', 'Votre compte Google a été dissocié. Vous pouvez toujours vous connecter avec votre mot de passe CloudDrop.');
    }

    if ($action === 'update_avatar') {
        $upload = $_FILES['avatar'] ?? null;
        if (!is_array($upload)) profile_redirect('error', 'Sélectionnez une photo de profil.');
        $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            $messages = [
                UPLOAD_ERR_INI_SIZE => 'La photo dépasse la limite autorisée par le serveur.',
                UPLOAD_ERR_FORM_SIZE => 'La photo dépasse 2 Mo.',
                UPLOAD_ERR_PARTIAL => 'La photo n’a été envoyée que partiellement.',
                UPLOAD_ERR_NO_FILE => 'Sélectionnez une photo de profil.',
            ];
            profile_redirect('error', $messages[$uploadError] ?? 'L’envoi de la photo a échoué.');
        }

        $temporaryPath = is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : '';
        $fileSize = (int)($upload['size'] ?? 0);
        if ($temporaryPath === '' || !is_uploaded_file($temporaryPath) || $fileSize < 1 || $fileSize > Avatar::MAX_BYTES) {
            profile_redirect('error', 'La photo doit être une image valide de 2 Mo maximum.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
        $rule = is_string($mime) ? (Avatar::allowedMimes()[$mime] ?? null) : null;
        $image = @getimagesize($temporaryPath);
        if ($rule === null || !is_array($image)
            || (int)($image[2] ?? 0) !== $rule['image_type']
            || (int)($image[0] ?? 0) < 1 || (int)($image[1] ?? 0) < 1
            || (int)$image[0] > Avatar::MAX_DIMENSION || (int)$image[1] > Avatar::MAX_DIMENSION
            || (int)$image[0] * (int)$image[1] > Avatar::MAX_PIXELS
        ) {
            profile_redirect('error', 'Utilisez une image JPEG, PNG ou WebP valide, de dimensions raisonnables.');
        }

        try {
            $filename = Avatar::newFilename($mime);
            if ($filename === null) throw new RuntimeException('Format de photo non autorisé.');
            $directory = Avatar::ensureDirectory();
            $target = $directory . DIRECTORY_SEPARATOR . $filename;
            if (!move_uploaded_file($temporaryPath, $target)) {
                throw new RuntimeException('Impossible d’enregistrer la photo.');
            }
            @chmod($target, 0600);
            $oldFilename = is_string($user['avatar_filename'] ?? null) ? $user['avatar_filename'] : '';
            try {
                $db->execute('UPDATE users SET avatar_filename = ? WHERE id = ?', [$filename, $userId]);
            } catch (Throwable $exception) {
                Avatar::delete($filename);
                throw $exception;
            }
            if (Avatar::validFilename($oldFilename)) Avatar::delete($oldFilename);
            profile_log($db, $userId, 'avatar', 'Photo de profil mise à jour');
            profile_redirect('success', 'Photo de profil mise à jour.');
        } catch (Throwable $exception) {
            error_log('CloudDrop avatar update failed: ' . $exception->getMessage());
            profile_redirect('error', 'Impossible de mettre à jour la photo de profil.');
        }
    }

    if ($action === 'remove_avatar') {
        $oldFilename = is_string($user['avatar_filename'] ?? null) ? $user['avatar_filename'] : '';
        if (!Avatar::validFilename($oldFilename)) profile_redirect('error', 'Aucune photo de profil à supprimer.');
        $db->execute('UPDATE users SET avatar_filename = NULL WHERE id = ?', [$userId]);
        Avatar::delete($oldFilename);
        profile_log($db, $userId, 'avatar', 'Photo de profil supprimée');
        profile_redirect('success', 'Photo de profil supprimée.');
    }

    if ($action === 'change_password') {
        $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirmation = is_string($_POST['confirm_new_password'] ?? null) ? $_POST['confirm_new_password'] : '';
        $passwordLength = function_exists('mb_strlen') ? mb_strlen($newPassword, 'UTF-8') : strlen($newPassword);
        if (!Auth::verifyCurrentPassword($currentPassword)) {
            profile_redirect('error', Auth::isSensitivePasswordRateLimited()
                ? 'Trop de tentatives. Réessayez plus tard.'
                : 'Mot de passe actuel incorrect.');
        }
        if ($passwordLength < 12) profile_redirect('error', 'Le nouveau mot de passe doit faire au moins 12 caractères.');
        if (strlen($newPassword) > 72) profile_redirect('error', 'Le mot de passe ne peut pas dépasser 72 octets.');
        if ($newPassword !== $confirmation) profile_redirect('error', 'Les nouveaux mots de passe ne correspondent pas.');

        $hash = password_hash($newPassword, PASSWORD_DEFAULT, ['cost' => BCRYPT_COST]);
        $version = (int)($_SESSION['session_version'] ?? 0);
        if ($db->execute('UPDATE users SET mdp = ?, password_auth_enabled = 1, session_version = session_version + 1 WHERE id = ? AND session_version = ?', [$hash, $userId, $version]) !== 1) {
            profile_redirect('error', 'Session expirée. Reconnectez-vous.');
        }
        $_SESSION['session_version'] = $version + 1;
        Auth::refreshSession();
        profile_log($db, $userId, 'password', 'Mot de passe modifié');
        AccountMail::notify($userId, 'Mot de passe modifié', 'Le mot de passe de votre compte CloudDrop a été modifié. Si vous n’êtes pas à l’origine de cette action, contactez le support.');
        profile_redirect('success', 'Mot de passe modifié avec succès.');
    }

    profile_redirect('error', 'Action de profil inconnue.');
}

$fm = new FileManager();
$userStats = $fm->getUserStats($userId);
$storageQuota = $fm->getUserStorageQuota($userId);
$storageUsed = max(0, (int)$userStats['total_size']);
$storagePercent = min(100, (int)floor(($storageUsed / $storageQuota) * 100));
$fileTypes = array_slice($userStats['by_extension'], 0, 5);
$hasAvatar = Avatar::validFilename(is_string($user['avatar_filename'] ?? null) ? $user['avatar_filename'] : null);
$initial = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr((string)$user['pseudo'], 0, 1, 'UTF-8'), 'UTF-8')
    : strtoupper(substr((string)$user['pseudo'], 0, 1));
$roleLabel = match ((string)$user['role']) {
    'super_admin' => 'Superadministrateur',
    'admin' => 'Administrateur',
    default => 'Utilisateur',
};
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <meta name="csrf-token" content="<?= Ui::escape($_SESSION[CSRF_TOKEN_NAME]) ?>">
    <title>Mon profil - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>

<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>

<main class="container-fluid px-3 px-sm-4 py-4 profile-page">
    <?= Ui::renderFlashMessages() ?>

    <div class="page-header fade-in profile-page-heading">
        <div>
            <span class="profile-kicker"><i class="bi bi-person-vcard" aria-hidden="true"></i> Espace personnel</span>
            <h1>Mon profil</h1>
            <p>Gérez votre identité, votre stockage et la sécurité de votre compte.</p>
        </div>
        <a href="/partages" class="btn-modern btn-outline-modern"><i class="bi bi-link-45deg" aria-hidden="true"></i> Mes liens</a>
    </div>

    <nav class="jump-links" aria-label="Réglages du profil">
        <a href="/profil/api"><i class="bi bi-key"></i> Clés API</a>
        <a href="#appearance">Apparence</a><a href="#accountSettingsTitle">Compte</a><a href="#securitySettingsTitle">Sécurité</a><a href="#appareils">Appareils</a><a href="#storageTitle">Stockage</a><a href="#fileTypesTitle">Types de fichiers</a>
    </nav>
    <section class="card-modern profile-hero fade-in fade-in-delay-1" aria-labelledby="profileIdentityTitle">
        <div class="profile-identity">
            <div class="profile-avatar-shell">
                <?php if ($hasAvatar): ?>
                    <img id="profileAvatarPreview" class="profile-avatar-image" src="/php/avatar.php?v=<?= rawurlencode((string)$user['avatar_filename']) ?>" alt="Photo de profil de <?= Ui::escape($user['pseudo']) ?>">
                    <span id="profileAvatarFallback" class="profile-avatar-fallback" hidden><?= Ui::escape($initial) ?></span>
                <?php else: ?>
                    <img id="profileAvatarPreview" class="profile-avatar-image" alt="" hidden>
                    <span id="profileAvatarFallback" class="profile-avatar-fallback"><?= Ui::escape($initial) ?></span>
                <?php endif; ?>
            </div>
            <div class="profile-identity-copy">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h2 id="profileIdentityTitle"><?= Ui::escape($user['pseudo']) ?></h2>
                    <span class="badge-modern badge-primary"><?= Ui::escape($roleLabel) ?></span>
                </div>
                <p>Membre depuis le <?= Ui::formatDate($user['created_at'] ?? null, 'd/m/Y') ?></p>
                <div class="profile-quick-stats" aria-label="Résumé du compte">
                    <span><strong><?= (int)$userStats['total_uploads'] ?></strong> fichier(s)</span>
                    <span><strong><?= FileManager::formatBytes($storageUsed) ?></strong> utilisés</span>
                    <?php if (!empty($userStats['last_upload'])): ?><span>Actif le <?= Ui::formatDate($userStats['last_upload'], 'd/m') ?></span><?php endif; ?>
                </div>
            </div>
        </div>

        <div class="profile-avatar-tools">
            <form method="POST" enctype="multipart/form-data" class="profile-avatar-form">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="action" value="update_avatar">
                <input id="profileAvatarInput" name="avatar" type="file" accept="image/jpeg,image/png,image/webp" hidden>
                <label for="profileAvatarInput" class="btn-modern btn-outline-modern"><i class="bi bi-camera" aria-hidden="true"></i> Choisir une photo</label>
                <button id="profileAvatarSubmit" type="submit" class="btn-modern btn-primary-modern" disabled><i class="bi bi-check-lg" aria-hidden="true"></i> Enregistrer</button>
                <small id="profileAvatarStatus" class="profile-avatar-status">JPEG, PNG ou WebP · 2 Mo maximum</small>
            </form>
            <?php if ($hasAvatar): ?>
                <form method="POST" data-confirm="Supprimer votre photo de profil ?" data-confirm-title="Supprimer la photo" data-confirm-tone="danger" data-confirm-button="Supprimer">
                    <?= Auth::csrfField() ?>
                    <input type="hidden" name="action" value="remove_avatar">
                    <button type="submit" class="btn-modern btn-ghost btn-sm"><i class="bi bi-trash3" aria-hidden="true"></i> Supprimer la photo</button>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <form class="card-modern appearance" method="post" id="appearance">
        <?= Auth::csrfField() ?>
        <input type="hidden" name="action" value="save_appearance">
        <fieldset>
            <legend>Apparence</legend>
            <div class="style-choices">
                <?php foreach (['liquid' => 'Liquid Glass', 'graphite' => 'Graphite', 'minimal' => 'Moderne minimaliste'] as $key => $name): ?>
                    <label class="style-choice <?= $key ?>">
                        <input type="radio" name="ui_style" value="<?= $key ?>" <?= ($user['ui_style'] ?? 'graphite') === $key ? 'checked' : '' ?>>
                        <span class="style-sample" aria-hidden="true"><i></i><i></i><i></i></span>
                        <span><?= $name ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <div class="style-actions">
            <small role="status">Le style s’applique aux modes clair et sombre.</small>
            <button type="submit" class="btn-modern btn-primary-modern">Enregistrer le style</button>
        </div>
    </form>

    <div class="row g-4 profile-layout">
        <div class="col-lg-7">
            <section class="card-modern profile-section fade-in fade-in-delay-2" aria-labelledby="accountSettingsTitle">
                <div class="card-header-modern">
                    <div><i class="bi bi-person-gear" aria-hidden="true"></i> <span id="accountSettingsTitle">Informations du compte</span></div>
                    <span class="profile-section-hint">Identité visible sur vos fichiers</span>
                </div>
                <div class="card-body-modern">
                    <form method="POST" class="profile-form">
                        <?= Auth::csrfField() ?>
                        <input type="hidden" name="action" value="update_profile">
                        <div class="form-group-modern mb-0">
                            <label for="profilePseudo">Pseudo</label>
                            <div class="profile-field-row">
                                <input id="profilePseudo" type="text" name="new_pseudo" class="form-control-modern" value="<?= Ui::escape($user['pseudo']) ?>" required minlength="3" maxlength="30" pattern="[a-zA-Z0-9_\-]+" title="Pseudo de 3 à 30 caractères. Utilisez les lettres de A à Z sans accent, les chiffres, - et _." autocomplete="username">
                                <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-save" aria-hidden="true"></i> Enregistrer</button>
                            </div>
                            <small>3 à 30 caractères : lettres, chiffres, tirets et underscores.</small>
                        </div>
                    </form>
                </div>
            </section>

            <?php
            $devices = (new SyncManager($db, $userId, (int)$_SESSION['session_version']))->devices();
            ?>
            <section id="appareils" class="card-modern profile-section fade-in" aria-labelledby="devicesTitle">
                <div class="card-header-modern">
                    <div><i class="bi bi-pc-display" aria-hidden="true"></i> <span id="devicesTitle">Appareils connectés</span></div>
                    <span class="profile-section-hint"><?= count($devices) ?> appareil(s)</span>
                </div>
                <div class="card-body-modern">
                    <?php if (!$devices): ?><p>Aucun appareil lié à ce compte.</p><?php endif ?>
                    <?php foreach ($devices as $pc): ?>
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 py-3 border-bottom">
                            <div>
                                <strong><?= Ui::escape($pc['name']) ?></strong>
                                <div class="small text-muted"><?= !$pc['valid'] ? 'Session expirée' : ($pc['online'] ? 'Vu récemment' : 'Hors ligne') ?>
                                · <?= $pc['last_seen'] ? Ui::formatDate($pc['last_seen']) : 'Jamais connecté' ?></div>
                            </div>
                            <form method="post" data-confirm="Déconnecter ce PC et arrêter ses synchronisations ? Les fichiers locaux seront conservés." data-confirm-title="Révoquer cet appareil" data-confirm-tone="danger">
                                <?= Auth::csrfField() ?>
                                <input type="hidden" name="device_id" value="<?= (int)$pc['id'] ?>">
                                <button name="action" value="revoke_device" class="btn-modern btn-outline-modern">Révoquer</button>
                            </form>
                        </div>
                    <?php endforeach ?>
                </div>
            </section>
            <section class="card-modern profile-section fade-in fade-in-delay-3" aria-labelledby="securitySettingsTitle">
                <div class="card-header-modern">
                    <div><i class="bi bi-shield-lock" aria-hidden="true"></i> <span id="securitySettingsTitle">Sécurité</span></div>
                    <span class="profile-section-hint">Votre mot de passe protège votre espace</span>
                </div>
                <div class="card-body-modern">
                    <?php if (Mailer::enabled()): ?>
                        <?php
                        $hasVerifiedEmail = !empty($mailAccount['email_verified_at']);
                        $canEditEmail = !empty($user['password_auth_enabled']);
                        $verifiedByGoogle = $hasVerifiedEmail && !empty($googleAccount['email_verified'])
                            && AccountMail::normalize($googleAccount['email']) === AccountMail::normalize($mailAccount['email']);
                        ?>
                        <h3 class="h6">Adresse e-mail de sécurité</h3>
                        <p class="profile-form-hint">CloudDrop utilise cette adresse pour les alertes de sécurité et la récupération du compte.</p>
                        <?php if ($hasVerifiedEmail): ?>
                            <div class="profile-google-status profile-email-status">
                                <i class="bi bi-envelope-check" aria-hidden="true"></i>
                                <strong><?= Ui::escape($mailAccount['email']) ?></strong>
                                <span><i class="bi bi-check-circle-fill" aria-hidden="true"></i> <?= $verifiedByGoogle ? 'Vérifiée par Google' : 'Vérifiée' ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($pendingMail !== null): ?>
                            <p class="profile-form-hint text-break" role="status">Confirmation en attente pour <strong><?= Ui::escape($pendingMail['email']) ?></strong>. Ouvrez le lien reçu à cette adresse.</p>
                        <?php endif; ?>
                        <?php if ($canEditEmail || !$hasVerifiedEmail): ?>
                            <details class="profile-security-action">
                                <summary class="btn-modern btn-outline-modern">
                                    <span><i class="bi bi-pencil" aria-hidden="true"></i>
                                        <?= $hasVerifiedEmail ? 'Changer d’adresse e-mail' : 'Confirmer mon adresse e-mail' ?>
                                    </span>
                                    <span><i class="bi bi-x-lg" aria-hidden="true"></i> Annuler</span>
                                </summary>
                                <form method="POST" class="profile-form mt-3">
                                    <?= Auth::csrfField() ?>
                                    <input type="hidden" name="action" value="verify_email">
                                    <div class="form-group-modern">
                                        <label for="profileEmail"><?= $hasVerifiedEmail ? 'Nouvelle adresse e-mail' : 'Adresse e-mail à confirmer' ?></label>
                                        <input id="profileEmail" name="email" type="email" autocomplete="email" maxlength="254" required class="form-control-modern"
                                               placeholder="vous@exemple.fr" aria-describedby="emailChangeHelp"
                                               value="<?= Ui::escape($pendingMail['email'] ?? ($hasVerifiedEmail ? '' : ($mailAccount['email'] ?? $googleAccount['email'] ?? ''))) ?>" <?= $canEditEmail ? '' : 'readonly' ?>>
                                        <small id="emailChangeHelp"><?= $hasVerifiedEmail
                                            ? 'Votre adresse actuelle reste active jusqu’à ce que vous confirmiez la nouvelle via le lien reçu par e-mail.'
                                            : 'Ouvrez le lien reçu par e-mail pour activer cette adresse de sécurité.' ?></small>
                                    </div>
                                    <?php if ($canEditEmail): ?>
                                        <div class="form-group-modern">
                                            <label for="emailPassword">Mot de passe actuel</label>
                                            <input id="emailPassword" name="current_password" type="password" autocomplete="current-password" class="form-control-modern" required>
                                        </div>
                                    <?php endif; ?>
                                    <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-envelope-paper" aria-hidden="true"></i> Envoyer le lien de confirmation</button>
                                </form>
                            </details>
                        <?php endif; ?>
                        <hr>
                    <?php endif; ?>
                    <?php if ($googleAccount !== null): ?>
                        <div class="profile-google-status" role="status">
                            <i class="bi bi-google" aria-hidden="true"></i>
                            <span>Compte Google lié : <strong><?= Ui::escape($googleAccount['email']) ?></strong></span>
                        </div>
                        <?php if (!empty($user['password_auth_enabled'])): ?>
                            <details class="profile-security-action">
                                <summary class="btn-modern btn-outline-modern">
                                    <span><i class="bi bi-link-45deg" aria-hidden="true"></i> Dissocier mon compte Google</span>
                                    <span><i class="bi bi-x-lg" aria-hidden="true"></i> Annuler</span>
                                </summary>
                                <form method="POST" class="profile-form mt-3" target="_self">
                                    <?= Auth::csrfField() ?>
                                    <input type="hidden" name="action" value="unlink_google">
                                    <div class="form-group-modern">
                                        <label for="unlinkGooglePassword">Mot de passe CloudDrop pour dissocier Google</label>
                                        <input id="unlinkGooglePassword" type="password" name="current_password" class="form-control-modern" required autocomplete="current-password">
                                    </div>
                                    <button type="submit" class="btn-modern btn-outline-modern"><i class="bi bi-link-45deg" aria-hidden="true"></i> Confirmer la dissociation</button>
                                    <small>Votre mot de passe CloudDrop restera actif pour vous connecter.</small>
                                </form>
                            </details>
                        <?php else: ?>
                            <p class="profile-google-status">Vous vous connectez avec Google. Pour changer d’adresse ou dissocier Google, créez d’abord un mot de passe CloudDrop.</p>
                        <?php endif; ?>
                    <?php elseif (empty($user['password_auth_enabled'])): ?>
                        <p class="profile-google-status" role="status"><i class="bi bi-google" aria-hidden="true"></i> Ce compte utilise Google pour se connecter.</p>
                    <?php elseif (GoogleOAuth::isConfigured()): ?>
                        <details class="profile-security-action">
                            <summary class="btn-modern btn-outline-modern">
                                <span><i class="bi bi-google" aria-hidden="true"></i> Lier mon compte Google</span>
                                <span><i class="bi bi-x-lg" aria-hidden="true"></i> Annuler</span>
                            </summary>
                            <form method="POST" action="/connexion/google" class="profile-form mt-3" target="_self" data-oauth-submit data-submit-label="Ouverture de Google…">
                                <?= Auth::csrfField() ?>
                                <input type="hidden" name="mode" value="link">
                                <div class="form-group-modern">
                                    <label for="googleLinkPassword">Mot de passe actuel pour lier Google</label>
                                    <input id="googleLinkPassword" type="password" name="current_password" class="form-control-modern" required autocomplete="current-password">
                                </div>
                                <button type="submit" class="btn-modern btn-outline-modern"><i class="bi bi-google" aria-hidden="true"></i> Continuer avec Google</button>
                            </form>
                        </details>
                    <?php else: ?>
                        <p class="text-muted">La connexion Google n’est pas encore configurée sur le serveur.</p>
                    <?php endif; ?>

                    <?php if (!empty($user['password_auth_enabled'])): ?>
                    <details class="profile-security-action">
                        <summary class="btn-modern btn-outline-modern">
                            <span><i class="bi bi-key" aria-hidden="true"></i> Changer de mot de passe</span>
                            <span><i class="bi bi-x-lg" aria-hidden="true"></i> Annuler</span>
                        </summary>
                        <form method="POST" class="profile-form mt-3">
                            <?= Auth::csrfField() ?>
                            <input type="hidden" name="action" value="change_password">
                            <div class="form-group-modern">
                                <label for="currentPassword">Mot de passe actuel</label>
                                <input id="currentPassword" type="password" name="current_password" class="form-control-modern" required autocomplete="current-password">
                            </div>
                            <div class="form-group-modern">
                                <label for="newPassword">Nouveau mot de passe</label>
                                <input id="newPassword" type="password" name="new_password" class="form-control-modern" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="profilePasswordHelp">
                                <div class="profile-password-strength" data-profile-password-strength hidden aria-live="polite">
                                    <div class="profile-password-strength-bars" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                                    <span data-profile-password-label></span>
                                </div>
                                <small id="profilePasswordHelp">Au moins 12 caractères, 72 octets maximum.</small>
                            </div>
                            <div class="form-group-modern">
                                <label for="confirmPassword">Confirmer le nouveau mot de passe</label>
                                <input id="confirmPassword" type="password" name="confirm_new_password" class="form-control-modern" required minlength="12" maxlength="72" autocomplete="new-password">
                            </div>
                            <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-key" aria-hidden="true"></i> Modifier le mot de passe</button>
                        </form>
                    </details>
                    <?php elseif ($googleAccount !== null && GoogleOAuth::isConfigured()): ?>
                    <details class="profile-security-action">
                        <summary class="btn-modern btn-outline-modern">
                            <span><i class="bi bi-key" aria-hidden="true"></i> Créer un mot de passe CloudDrop</span>
                            <span><i class="bi bi-x-lg" aria-hidden="true"></i> Annuler</span>
                        </summary>
                        <form method="POST" class="profile-form mt-3" target="_self" data-oauth-submit data-submit-label="Confirmation Google…">
                            <?= Auth::csrfField() ?>
                            <input type="hidden" name="action" value="start_google_password_setup">
                            <div class="form-group-modern">
                                <label for="newPassword">Créer un mot de passe CloudDrop</label>
                                <input id="newPassword" type="password" name="new_password" class="form-control-modern" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="profilePasswordHelp">
                                <div class="profile-password-strength" data-profile-password-strength hidden aria-live="polite">
                                    <div class="profile-password-strength-bars" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                                    <span data-profile-password-label></span>
                                </div>
                                <small id="profilePasswordHelp">Au moins 12 caractères, 72 octets maximum.</small>
                            </div>
                            <div class="form-group-modern">
                                <label for="confirmPassword">Confirmer le mot de passe</label>
                                <input id="confirmPassword" type="password" name="confirm_new_password" class="form-control-modern" required minlength="12" maxlength="72" autocomplete="new-password">
                            </div>
                            <p class="profile-form-hint">Google vous demandera de confirmer votre identité avant d’activer ce mot de passe.</p>
                            <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-key" aria-hidden="true"></i> Créer mon mot de passe</button>
                        </form>
                    </details>
                    <?php else: ?>
                    <p class="text-muted mb-0">L’authentification par mot de passe CloudDrop est désactivée pour ce compte.</p>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <aside class="col-lg-5">
            <section class="card-modern profile-section profile-storage fade-in fade-in-delay-2" aria-labelledby="storageTitle">
                <div class="card-header-modern"><i class="bi bi-hdd-stack" aria-hidden="true"></i> <span id="storageTitle">Mon stockage</span></div>
                <div class="card-body-modern">
                    <div class="profile-storage-value"><strong><?= FileManager::formatBytes($storageUsed) ?></strong><span>sur <?= FileManager::formatBytes($storageQuota) ?></span></div>
                    <div class="progress-modern" role="progressbar" aria-label="Espace de stockage utilisé" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $storagePercent ?>">
                        <div class="progress-bar-modern" style="width:<?= $storagePercent ?>%"></div>
                    </div>
                    <p><?= FileManager::formatBytes(max(0, $storageQuota - $storageUsed)) ?> disponibles</p>
                    <a href="/upload" class="btn-modern btn-outline-modern w-100"><i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Ajouter des fichiers</a>
                </div>
            </section>

            <section class="card-modern profile-section fade-in fade-in-delay-3" aria-labelledby="fileTypesTitle">
                <div class="card-header-modern"><i class="bi bi-pie-chart" aria-hidden="true"></i> <span id="fileTypesTitle">Mes types de fichiers</span></div>
                <div class="card-body-modern">
                    <?php if ($fileTypes === []): ?>
                        <div class="profile-empty"><i class="bi bi-inbox" aria-hidden="true"></i><p>Vos prochains fichiers apparaîtront ici.</p></div>
                    <?php else: ?>
                        <ul class="profile-file-types">
                            <?php foreach ($fileTypes as $extension): ?>
                                <li><span><?= FileManager::getFileIcon((string)$extension['file_extension']) ?> .<?= Ui::escape($extension['file_extension']) ?></span><strong><?= (int)$extension['count'] ?></strong></li>
                            <?php endforeach; ?>
                        </ul>
                        <a href="/fichiers" class="profile-subtle-link">Voir tous mes fichiers <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                    <?php endif; ?>
                </div>
            </section>

            <section class="profile-safety-note fade-in fade-in-delay-4">
                <i class="bi bi-shield-check" aria-hidden="true"></i>
                <div><strong>Fichiers chiffrés</strong><p>Vos fichiers et leurs noms sont chiffrés lorsqu’ils sont stockés sur le serveur. La clé de chiffrement est conservée séparément; votre photo de profil reste également dans un stockage privé.</p></div>
            </section>
        </aside>
    </div>

    <section class="account-deletion-zone" aria-labelledby="accountDeletionTitle">
        <div class="account-deletion-heading">
            <div class="account-deletion-icon" aria-hidden="true"><i class="bi bi-person-x"></i></div>
            <div>
                <h2 id="accountDeletionTitle">Supprimer mon compte</h2>
                <p>La fermeture du compte est définitive.</p>
            </div>
        </div>
        <div class="account-deletion-warning" id="accountDeletionWarning">
            <p><strong>La suppression effacera définitivement :</strong></p>
            <ul>
                <li>vos fichiers, dossiers, photo de profil et transferts en cours;</li>
                <li>vos liens de partage et l’accès aux dossiers que vous partagez;</li>
                <li>vos identifiants CloudDrop et votre historique associé.</li>
            </ul>
            <p class="mb-0">Les fichiers appartenant à d’autres personnes, même placés dans vos dossiers, seront conservés à la racine de leur espace.</p>
        </div>

        <?php if (($user['role'] ?? '') === 'super_admin' || (int)$user['id'] === SUPER_ADMIN_ID): ?>
            <p class="account-deletion-protected mb-0">Le compte super-administrateur principal est protégé.</p>
        <?php elseif (empty($user['password_auth_enabled']) && ($googleAccount === null || !GoogleOAuth::isConfigured())): ?>
            <p class="account-deletion-protected mb-0">Pour supprimer ce compte Google, la reconnexion Google doit être configurée et liée à ce compte. Contactez l’administrateur du site.</p>
        <?php else: ?>
            <form method="POST" class="account-deletion-form" target="_self" data-oauth-submit data-submit-label="<?= empty($user['password_auth_enabled']) ? 'Confirmation Google…' : 'Suppression en cours…' ?>">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="action" value="delete_account">
                <div class="form-group-modern">
                    <label for="accountDeletionConfirmation">Tapez « <?= Ui::escape(AccountDeletion::CONFIRMATION_PHRASE) ?> » pour confirmer</label>
                    <input id="accountDeletionConfirmation" name="confirmation" type="text" class="form-control-modern" required maxlength="60" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="accountDeletionWarning accountDeletionConfirmationHelp">
                    <small id="accountDeletionConfirmationHelp" class="form-hint">La casse et les espaces ajoutés au début ou à la fin ne bloquent pas la confirmation.</small>
                </div>
                <?php if (!empty($user['password_auth_enabled'])): ?>
                    <div class="form-group-modern">
                        <label for="accountDeletionPassword">Mot de passe actuel</label>
                        <input id="accountDeletionPassword" name="current_password" type="password" class="form-control-modern" required autocomplete="current-password">
                    </div>
                    <p class="account-deletion-reauth">La suppression sera exécutée après vérification de votre mot de passe.</p>
                <?php else: ?>
                    <p class="account-deletion-reauth">Choisissez le même compte Google que celui déjà lié à CloudDrop. Si vous en choisissez un autre, la suppression sera refusée.</p>
                <?php endif; ?>
                <button type="submit" class="btn-modern btn-danger-modern"><i class="bi bi-trash3" aria-hidden="true"></i> Supprimer définitivement mon compte</button>
            </form>
        <?php endif; ?>
    </section>
</main>

<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/profile.js') ?>" defer></script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>

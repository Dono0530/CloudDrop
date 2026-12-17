<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

if (!Mailer::enabled()) render_error_page(404);

$action = $_GET['action'] ?? 'request';
if (!in_array($action, ['request', 'verify', 'reset'], true)) render_error_page(404);
$error = '';
$success = '';
$token = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? null)) {
        $error = 'Jeton de sécurité invalide. Rechargez la page.';
    } elseif ($action === 'request') {
        if (defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED && !Auth::verifyTurnstile($_POST['cf-turnstile-response'] ?? '')) {
            $error = 'Vérification anti-robot échouée. Réessayez.';
        } elseif (($email = AccountMail::normalize($_POST['email'] ?? null)) === null) {
            $error = 'Saisissez une adresse e-mail valide.';
        } else {
            try {
                AccountMail::requestReset($email);
            } catch (Throwable $e) {
                error_log('CloudDrop: demande de récupération indisponible.');
            }
            $success = 'Si cette adresse est vérifiée sur un compte éligible, vous recevrez un lien de réinitialisation.';
        }
    } elseif ($action === 'verify') {
        if (AccountMail::consume($token, 'verify')) {
            $success = 'Votre adresse e-mail a été vérifiée. Vous pouvez vous reconnecter.';
        } else {
            $error = 'Ce lien est invalide, expiré ou déjà utilisé. Demandez un nouveau lien depuis votre profil.';
        }
    } else {
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirmation = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $length = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
        if ($length < 12 || strlen($password) > 72) {
            $error = 'Le mot de passe doit comporter au moins 12 caractères et 72 octets maximum.';
        } elseif (!hash_equals($password, $confirmation)) {
            $error = 'Les mots de passe ne correspondent pas.';
        } elseif (AccountMail::consume($token, 'reset', $password)) {
            $success = 'Votre mot de passe a été réinitialisé. Connectez-vous de nouveau.';
        } else {
            $error = 'Ce lien est invalide, expiré ou déjà utilisé. Demandez un nouveau lien.';
        }
    }
}
$title = match ($action) {
    'verify' => 'Vérifier mon adresse e-mail',
    'reset' => 'Choisir un nouveau mot de passe',
    default => 'Mot de passe oublié',
};
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <title><?= Ui::escape($title) ?> - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<main class="auth-page">
    <div class="auth-card card-modern"><div class="card-body-modern">
        <div class="auth-header">
            <span class="auth-logo"><i class="bi bi-envelope-check" aria-hidden="true"></i></span>
            <h1><?= Ui::escape($title) ?></h1>
            <p><?= $action === 'request' ? 'Récupérez votre accès avec votre adresse vérifiée.' : 'Confirmez votre demande de sécurité.' ?></p>
        </div>
        <?php if ($error !== ''): ?><div class="alert-modern alert-danger-modern" role="alert"><?= Ui::escape($error) ?></div><?php endif; ?>
        <?php if ($success !== ''): ?><div class="alert-modern alert-success-modern" role="status"><?= Ui::escape($success) ?></div><?php endif; ?>
        <?php if ($success === ''): ?>
        <form method="post">
            <?= Auth::csrfField() ?>
            <?php if ($action === 'request'): ?>
                <div class="form-group-modern">
                    <label for="email">Adresse e-mail</label>
                    <input type="email" name="email" id="email" maxlength="254" autocomplete="email" class="form-control-modern" required>
                </div>
                <?php if (defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED): ?>
                    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                    <div class="turnstile-container my-3"><div class="cf-turnstile" data-sitekey="<?= Ui::escape(TURNSTILE_SITE_KEY) ?>"></div></div>
                <?php endif; ?>
            <?php else: ?>
                <input type="hidden" name="token" id="mailToken" value="<?= Ui::escape($token) ?>">
                <p id="missingMailToken" class="alert-modern alert-danger-modern" hidden>Ouvrez le lien reçu par e-mail pour poursuivre.</p>
                <?php if ($action === 'reset'): ?>
                    <div class="form-group-modern">
                        <label for="password">Nouveau mot de passe</label>
                        <input type="password" id="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" class="form-control-modern" required>
                    </div>
                    <div class="form-group-modern">
                        <label for="confirm_password">Confirmer le mot de passe</label>
                        <input type="password" id="confirm_password" name="confirm_password" minlength="12" maxlength="72" autocomplete="new-password" class="form-control-modern" required>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <button type="submit" id="mailSubmit" class="btn-modern btn-primary-modern btn-lg w-100" style="justify-content:center"><?= $action === 'request' ? 'Envoyer le lien' : 'Confirmer' ?></button>
        </form>
        <?php endif; ?>
        <p class="mt-4 text-center"><a href="/auth/login.php">Retour à la connexion</a></p>
        <?php if ($action === 'reset'): ?><p class="text-center"><a href="/auth/mail.php">Demander un nouveau lien</a></p><?php endif; ?>
    </div></div>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php if ($action !== 'request' && $success === ''): ?>
<script<?= Ui::cspNonceAttribute() ?>>
    const tokenField = document.getElementById('mailToken');
    const fragment = location.hash.slice(1);
    if (/^[a-f0-9]{64}$/.test(fragment)) {
        tokenField.value = fragment;
        history.replaceState(null, '', location.pathname + location.search);
    }
    if (!/^[a-f0-9]{64}$/.test(tokenField.value)) {
        document.getElementById('mailSubmit').disabled = true;
        document.getElementById('missingMailToken').hidden = false;
    }
</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>

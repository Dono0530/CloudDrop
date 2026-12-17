<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';

if (Auth::isLoggedIn()) {
    header('Location: /index.php');
    exit;
}

$error = '';
$flashMessages = Ui::consumeFlash();
$success = $flashMessages['success'];
$error = $flashMessages['error'];
$googleAuthError = is_string($_SESSION['google_auth_error'] ?? null) ? $_SESSION['google_auth_error'] : '';
unset($_SESSION['google_auth_error']);
$banNotice = (string)($_SESSION['ban_notice'] ?? '');
unset($_SESSION['ban_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'Jeton de sécurité invalide. Rechargez la page.';
    } elseif (defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED && !Auth::verifyTurnstile($_POST['cf-turnstile-response'] ?? '')) {
        $error = 'Vérification anti-robot échouée. Veuillez réessayer.';
    } else {
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $result = Auth::login($username, $password);
        if ($result['success']) {
            header('Location: /index.php');
            exit;
        } else {
            $error = $result['error'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <title>Connexion - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<div class="auth-page">
    <div class="auth-card card-modern">
        <div class="card-body-modern">
            <div class="auth-header">
                <span class="auth-logo"><i class="bi bi-cloud-fill"></i></span>
                <h1>CloudDrop</h1>
                <p>Connectez-vous pour accéder à vos fichiers</p>
            </div>

            <?php if ($banNotice): ?>
                <div class="alert-modern alert-danger-modern">
                    <i class="bi bi-person-slash"></i> <?= Ui::escape($banNotice) ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert-modern alert-danger-modern">
                    <i class="bi bi-exclamation-triangle-fill"></i> <?= Ui::escape($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert-modern alert-success-modern">
                    <i class="bi bi-check-circle-fill"></i> <?= Ui::escape($success) ?>
                </div>
            <?php endif; ?>

            <?php if ($googleAuthError !== ''): ?>
                <div class="alert-modern alert-danger-modern" role="alert">
                    <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> <?= Ui::escape($googleAuthError) ?>
                </div>
            <?php endif; ?>

            <p class="collection-notice">CloudDrop utilise vos identifiants pour gérer votre accès et Cloudflare Turnstile pour prévenir les abus. La connexion Google est facultative. Consultez les <a href="/legal.php?page=cgu">CGU</a> et la <a href="/legal.php?page=confidentialite">politique de confidentialité</a> avant de continuer.</p>
            <form method="POST" autocomplete="off">
                <?= Auth::csrfField() ?>

                <div class="form-group-modern">
                    <label for="username">Nom d'utilisateur</label>
                    <input type="text" id="username" name="username" class="form-control-modern"
                           placeholder="Votre pseudo" required autofocus
                           value="<?= Ui::escape(is_string($_POST['username'] ?? null) ? $_POST['username'] : '') ?>">
                </div>

                <div class="form-group-modern">
                    <label for="password">Mot de passe</label>
                    <input type="password" id="password" name="password" class="form-control-modern"
                           placeholder="Votre mot de passe" required>
                </div>

                <?php if (Mailer::enabled()): ?><p class="text-end"><a href="/auth/mail.php">Mot de passe oublié ?</a></p><?php endif; ?>
                <?php if (defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED): ?>
                <div class="turnstile-container" style="margin-top:1rem;display:flex;justify-content:center;">
                    <script<?= Ui::cspNonceAttribute() ?>>
                    window.cloudDropTurnstileValid = false;
                    window.updateCloudDropTurnstileLogin = function (valid, text) {
                        window.cloudDropTurnstileValid = valid;
                        var apply = function () {
                            var button = document.getElementById('loginSubmit');
                            var status = document.getElementById('loginTurnstileStatus');
                            if (!button || !status) return;
                            button.disabled = !valid;
                            status.textContent = text;
                            status.classList.toggle('is-valid', valid);
                            status.classList.toggle('is-error', !valid && text.indexOf('impossible') !== -1);
                        };
                        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', apply, { once: true });
                        else apply();
                    };
                    window.cloudDropTurnstileSuccess = function () { window.updateCloudDropTurnstileLogin(true, 'Vérification anti-robot validée.'); };
                    window.cloudDropTurnstileExpired = function () { window.updateCloudDropTurnstileLogin(false, 'La vérification a expiré. Veuillez la refaire.'); };
                    window.cloudDropTurnstileError = function () { window.updateCloudDropTurnstileLogin(false, 'Vérification impossible. Rechargez la page.'); };
                    </script>
                    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                    <div class="cf-turnstile" data-sitekey="<?= Ui::escape(TURNSTILE_SITE_KEY) ?>" data-callback="cloudDropTurnstileSuccess" data-expired-callback="cloudDropTurnstileExpired" data-error-callback="cloudDropTurnstileError"></div>
                </div>
                <p id="loginTurnstileStatus" class="turnstile-login-status" role="status" aria-live="polite"><i class="bi bi-shield-check" aria-hidden="true"></i> Vérification anti-robot en attente…</p>
                <?php endif; ?>

                <button id="loginSubmit" type="submit" class="btn-modern btn-primary-modern btn-lg w-100" style="justify-content:center;" <?= defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED ? 'disabled aria-describedby="loginTurnstileStatus"' : '' ?>>
                    <i class="bi bi-box-arrow-in-right"></i> Se connecter
                </button>
            </form>

            <?php if (GoogleOAuth::isConfigured()): ?>
                <div class="auth-provider-separator"><span>ou</span></div>
                <a class="btn-modern btn-outline-modern google-auth-button" href="/auth/google_start.php">
                    <i class="bi bi-google" aria-hidden="true"></i> Continuer avec Google
                </a>
            <?php endif; ?>

            <p style="text-align:center; margin-top:1.25rem; font-size:0.9rem; color:var(--text-muted);">
                Pas encore de compte ?
                <a href="/auth/register.php" style="color:var(--primary); text-decoration:none; font-weight:500;">Créer un compte</a>
            </p>
        </div>
    </div>
</div>

<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


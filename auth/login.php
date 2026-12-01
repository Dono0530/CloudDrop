<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';

if (Auth::isLoggedIn()) {
    header('Location: /index.php');
    exit;
}

$error = '';
$success = '';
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
    <title>Connexion - CloudDrop</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous" rel="stylesheet">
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

                <button type="submit" class="btn-modern btn-primary-modern btn-lg w-100" style="justify-content:center;">
                    <i class="bi bi-box-arrow-in-right"></i> Se connecter
                </button>

                <?php if (defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED): ?>
                <div class="turnstile-container" style="margin-top:1rem;display:flex;justify-content:center;">
                    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                    <div class="cf-turnstile" data-sitekey="<?= Ui::escape(TURNSTILE_SITE_KEY) ?>"></div>
                </div>
                <?php endif; ?>
            </form>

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


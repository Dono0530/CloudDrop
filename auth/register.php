<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';

if (Auth::isLoggedIn()) {
    header('Location: /index.php');
    exit;
}

$error = '';
$usernameError = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'Jeton de sécurité invalide. Rechargez la page.';
    } elseif (defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED
        && !Auth::verifyTurnstile($_POST['cf-turnstile-response'] ?? '')) {
        $error = 'Vérification anti-robot échouée. Veuillez réessayer.';
    } else {
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $email = AccountMail::normalize($_POST['email'] ?? null);
        $result = Auth::register($username, $password, $confirm, $email);

        if ($result['success']) {
            if (Mailer::enabled()) $result['message'] .= ' Confirmez votre adresse e-mail pour accéder à CloudDrop. Connectez-vous pour demander un nouveau lien.';
            $success = $result['message'] . ' <a href="/auth/login.php">Connectez-vous</a>';
        } else {
            if (($result['field'] ?? '') === 'username') {
                $usernameError = $result['error'];
            } else {
                $error = $result['error'];
            }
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
    <title>Inscription - CloudDrop</title>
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
                <span class="auth-logo"><i class="bi bi-rocket-takeoff"></i></span>
                <h1>Créer un compte</h1>
                <p>Rejoignez le CloudDrop</p>
            </div>

            <?php if ($error): ?>
                <div class="alert-modern alert-danger-modern">
                    <i class="bi bi-exclamation-triangle-fill"></i> <?= Ui::escape($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert-modern alert-success-modern">
                    <i class="bi bi-check-circle-fill"></i> <?= $success ?>
                </div>
            <?php endif; ?>

            <p class="collection-notice">CloudDrop utilise vos identifiants pour gérer votre accès et Cloudflare Turnstile pour prévenir les abus. La connexion Google est facultative. Consultez les <a href="/legal.php?page=cgu">CGU</a> et la <a href="/legal.php?page=confidentialite">politique de confidentialité</a> avant de continuer.</p>
            <form method="POST" autocomplete="off">
                <?= Auth::csrfField() ?>

                <div class="form-group-modern">
                    <label for="username">Nom d'utilisateur</label>
                    <input type="text" id="username" name="username" class="form-control-modern"
                           placeholder="Ex. Camille_42" required autocomplete="username"
                           pattern="[a-zA-Z0-9_\-]{3,30}" aria-describedby="usernameHint"
                           title="Nom d’utilisateur de 3 à 30 caractères, sans espace ni accent. Utilisez les lettres de A à Z, les chiffres, - et _."
                           <?= $usernameError !== '' ? 'aria-invalid="true" autofocus' : '' ?>
                           value="<?= Ui::escape(is_string($_POST['username'] ?? null) ? $_POST['username'] : '') ?>">
                    <?php if ($usernameError !== ''): ?>
                        <div id="usernameHint" class="alert-modern alert-danger-modern mt-2" role="alert"><?= Ui::escape($usernameError) ?></div>
                    <?php else: ?>
                        <small id="usernameHint">3 à 30 caractères. Lettres de A à Z sans accent, chiffres, tirets (-) et tirets bas (_).</small>
                    <?php endif; ?>
                </div>

                <?php if (Mailer::enabled()): ?>
                    <div class="form-group-modern">
                        <label for="email">Adresse e-mail</label>
                        <input type="email" id="email" name="email" maxlength="254" autocomplete="email" class="form-control-modern" required value="<?= Ui::escape(AccountMail::normalize($_POST['email'] ?? null) ?? '') ?>">
                        <small>Pour vérifier votre adresse et récupérer votre accès.</small>
                    </div>
                <?php endif; ?>

                <div class="form-group-modern">
                    <label for="password">Mot de passe</label>
                    <input type="password" id="password" name="password" class="form-control-modern"
                           placeholder="Minimum 12 caractères" required minlength="12" maxlength="72">
                    <div class="password-strength">
                        <div class="strength-bar" id="strengthBar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div>
                    </div>
                    <small id="strengthText" aria-live="polite" style="font-size:0.75rem;color:var(--text-muted);"></small>
                </div>

                <div class="form-group-modern">
                    <label for="confirm_password">Confirmer le mot de passe</label>
                    <input type="password" id="confirm_password" name="confirm_password" class="form-control-modern"
                           placeholder="Retapez votre mot de passe" required minlength="8">
                </div>

                <?php if (defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED): ?>
                <div class="turnstile-container" style="margin:1rem 0;display:flex;justify-content:center;">
                    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                    <div class="cf-turnstile" data-sitekey="<?= Ui::escape(TURNSTILE_SITE_KEY) ?>"></div>
                </div>
                <?php endif; ?>

                <button type="submit" class="btn-modern btn-primary-modern btn-lg w-100" style="justify-content:center;">
                    <i class="bi bi-person-plus"></i> Créer mon compte
                </button>
            </form>

            <?php if (GoogleOAuth::isConfigured()): ?>
                <div class="auth-provider-separator"><span>ou</span></div>
                <a class="btn-modern btn-outline-modern google-auth-button" href="/auth/google_start.php">
                    <i class="bi bi-google" aria-hidden="true"></i> Continuer avec Google
                </a>
            <?php endif; ?>

            <p style="text-align:center; margin-top:1.25rem; font-size:0.9rem; color:var(--text-muted);">
                Déjà un compte ?
                <a href="/auth/login.php">Se connecter</a>
            </p>
        </div>
    </div>
</div>

<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script<?= Ui::cspNonceAttribute() ?>>
function checkPasswordStrength(password) {
    const bar = document.getElementById('strengthBar');
    const text = document.getElementById('strengthText');
    let score = 0;
    if (password.length >= 8) score++;
    if (password.length >= 12) score++;
    if (/[A-Z]/.test(password) && /[a-z]/.test(password)) score++;
    if (/[0-9]/.test(password)) score++;
    if (/[^A-Za-z0-9]/.test(password)) score++;

    const levels = [
        { label: '', width: 0, color: '' },
        { label: 'Faible', width: 25, color: '--danger' },
        { label: 'Moyen', width: 50, color: '--warning' },
        { label: 'Bon', width: 75, color: '--accent' },
        { label: 'Bon', width: 75, color: '--accent' },
        { label: 'Fort', width: 100, color: '--success' },
    ];
    const level = levels[Math.min(score, levels.length - 1)];
    const color = level.color ? getComputedStyle(document.documentElement).getPropertyValue(level.color).trim() : 'transparent';

    bar.className = 'strength-bar';
    bar.style.width = level.width + '%';
    bar.style.backgroundColor = color;
    bar.setAttribute('aria-valuenow', String(level.width));
    text.textContent = level.label ? 'Force : ' + level.label : '';
    text.style.color = level.color ? color : 'var(--text-muted)';
}
document.getElementById('password').addEventListener('input', event => checkPasswordStrength(event.currentTarget.value));
</script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


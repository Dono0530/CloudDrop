<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

if (!Mailer::enabled()) render_error_page(404);

$action = $_GET['action'] ?? 'request';
if (!in_array($action, ['request', 'verify', 'reset', 'pending'], true)) render_error_page(404);
$pending = $action === 'pending';
if ($pending) {
    Auth::requireLogin();
    if (empty($_SESSION['needs_email_verification'])) {
        header('Location: /index.php');
        exit;
    }
    $userId = (int)$_SESSION['user_id'];
    $account = Database::getInstance()->fetchOne(
        "SELECT COALESCE(t.email, u.email) AS address FROM users u LEFT JOIN email_tokens t
         ON t.user_id=u.id AND t.purpose='verify' AND t.expires_at>NOW() AND t.session_version=u.session_version
         WHERE u.id=?", [$userId]
    );
    $address = $account['address'] ?? '';
}
$error = '';
$success = '';
$token = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? null)) {
        $error = 'Jeton de sécurité invalide. Rechargez la page.';
    } elseif ($pending) {
        $address = AccountMail::normalize($_POST['email'] ?? null);
        $password = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        if ($address === null) {
            $error = 'Saisissez une adresse e-mail valide.';
        } elseif (!Auth::verifyCurrentPassword($password)) {
            $error = 'Mot de passe incorrect ou trop de tentatives.';
        } else {
            try {
                if (AccountMail::requestVerification($userId, $address, (int)$_SESSION['session_version'])) {
                    $success = 'Lien envoyé. Ouvrez le dernier message reçu et confirmez votre adresse.';
                } else {
                    $error = 'Envoi indisponible ou limite atteinte. Réessayez plus tard.';
                }
            } catch (DomainException $e) {
                $error = $e->getMessage();
            } catch (Throwable $e) {
                $error = 'Envoi indisponible. Réessayez plus tard.';
            }
        }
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
            $success = 'Votre adresse e-mail a été vérifiée.';
        } else {
            $error = 'Ce lien est invalide, expiré ou déjà utilisé. Connectez-vous pour demander un nouveau lien.';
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
    'pending' => 'Confirmez votre adresse e-mail',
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
            <?php if ($pending): ?>
                <p>Pour accéder à vos fichiers, ouvrez le lien reçu par e-mail. Il reste valable 24 heures.</p>
                <p class="small">Aucun message reçu ? Vérifiez vos indésirables ou demandez un lien ci-dessous. Vous pouvez aussi corriger votre adresse.</p>
            <?php else: ?>
            <p><?= $action === 'request' ? 'Récupérez votre accès avec votre adresse vérifiée.' : 'Confirmez votre demande de sécurité.' ?></p>
            <?php endif; ?>
        </div>
        <?php if ($error !== ''): ?><div class="alert-modern alert-danger-modern" role="alert"><?= Ui::escape($error) ?></div><?php endif; ?>
        <?php if ($success !== ''): ?><div class="alert-modern alert-success-modern" role="status"><?= Ui::escape($success) ?></div><?php endif; ?>
        <?php if ($success === ''): ?>
        <form method="post">
            <?= Auth::csrfField() ?>
            <?php if ($pending): ?>
                <div class="form-group-modern">
                    <label for="email">Adresse e-mail</label>
                    <input type="email" name="email" id="email" value="<?= Ui::escape($address ?? '') ?>" maxlength="254" autocomplete="email" class="form-control-modern" required>
                </div>
                <div class="form-group-modern">
                    <label for="currentPassword">Mot de passe CloudDrop</label>
                    <input type="password" name="current_password" id="currentPassword" autocomplete="current-password" class="form-control-modern" required>
                </div>
            <?php elseif ($action === 'request'): ?>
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
            <button type="submit" id="mailSubmit" class="btn-modern btn-primary-modern btn-lg w-100" style="justify-content:center"><?= ($pending || $action === 'request') ? 'Envoyer le lien' : 'Confirmer' ?></button>
        </form>
        <?php endif; ?>
        <?php if ($pending): ?>
            <p class="mt-4 text-center"><a href="/index.php">J’ai confirmé mon adresse</a></p>
            <form action="/auth/logout.php" method="post" class="text-center">
                <?= Auth::csrfField() ?>
                <button class="btn-modern btn-outline-modern" type="submit">Se déconnecter</button>
            </form>
        <?php elseif (Auth::isLoggedIn()): ?>
            <p class="mt-4 text-center"><a href="/index.php">Continuer vers CloudDrop</a></p>
        <?php else: ?>
            <p class="mt-4 text-center"><a href="/auth/login.php">Retour à la connexion</a></p>
        <?php endif; ?>
        <?php if ($action === 'reset'): ?><p class="text-center"><a href="/auth/mail.php">Demander un nouveau lien</a></p><?php endif; ?>
    </div></div>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php if (!$pending && $action !== 'request' && $success === ''): ?>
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

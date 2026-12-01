<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireLogin();

require_once __DIR__ . '/../includes/FileManager.php';

$fm = new FileManager();
$user = Auth::getUser();
$userStats = $fm->getUserStats($_SESSION['user_id']);

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'Jeton de sécurité invalide.';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'update_profile') {
            $newPseudo = is_string($_POST['new_pseudo'] ?? null) ? trim($_POST['new_pseudo']) : '';
            $isRootAccount = ($user['role'] ?? '') === 'superadmin'
                || strcasecmp((string)($user['pseudo'] ?? ''), 'Dono0530') === 0;
            if ($isRootAccount && strcasecmp($newPseudo, 'Dono0530') !== 0) {
                $error = 'Le pseudo du superadmin ne peut pas être modifié.';
            } elseif (!$isRootAccount && strcasecmp($newPseudo, 'Dono0530') === 0) {
                $error = 'Ce pseudo est réservé.';
            } elseif (strlen($newPseudo) < 3 || strlen($newPseudo) > 30) {
                $error = 'Le pseudo doit faire entre 3 et 30 caractères.';
            } elseif (!preg_match('/^[a-zA-Z0-9_-]+$/', $newPseudo)) {
                $error = 'Caractères autorisés : lettres, chiffres, tirets et underscores.';
            } else {
                $db = Database::getInstance();
                $exists = $db->fetchOne("SELECT id FROM users WHERE pseudo = ? AND id != ?", [$newPseudo, $_SESSION['user_id']]);
                if ($exists) { $error = 'Ce pseudo est déjà pris.'; }
                else {
                    $db->execute("UPDATE users SET pseudo = ? WHERE id = ?", [$newPseudo, $_SESSION['user_id']]);
                    $_SESSION['username'] = $newPseudo;
                    $success = 'Profil mis à jour.'; $user = Auth::getUser();
                }
            }
        }
        if ($action === 'change_password') {
            $currentPw = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
            $newPw = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
            $confirmPw = is_string($_POST['confirm_new_password'] ?? null) ? $_POST['confirm_new_password'] : '';
            $db = Database::getInstance();
            $row = $db->fetchOne("SELECT mdp FROM users WHERE id = ?", [$_SESSION['user_id']]);
            if (!password_verify($currentPw, $row['mdp'])) { $error = 'Mot de passe actuel incorrect.'; }
            elseif ((function_exists('mb_strlen') ? mb_strlen($newPw, 'UTF-8') : strlen($newPw)) < 12) { $error = 'Le nouveau mot de passe doit faire au moins 12 caractères.'; }
            elseif (strlen($newPw) > 72) { $error = 'Le mot de passe ne peut pas dépasser 72 octets.'; }
            elseif ($newPw !== $confirmPw) { $error = 'Les nouveaux mots de passe ne correspondent pas.'; }
            else {
                $hashed = password_hash($newPw, PASSWORD_DEFAULT, ['cost' => BCRYPT_COST]);
                $db->execute("UPDATE users SET mdp = ? WHERE id = ?", [$hashed, $_SESSION['user_id']]);
                $success = 'Mot de passe modifié avec succès.';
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
    <title>Profil - CloudDrop</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous" rel="stylesheet">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>

<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>

<main class="container-fluid px-4 py-4" style="max-width:800px;">
    <div class="page-header fade-in">
        <h1><i class="bi bi-person-circle"></i> Mon profil</h1>
        <p>Gérez votre compte et vos paramètres</p>
    </div>

    <?php if ($success): ?>
        <div class="alert-modern alert-success-modern fade-in"><i class="bi bi-check-circle-fill"></i> <?= Ui::escape($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert-modern alert-danger-modern fade-in"><i class="bi bi-exclamation-triangle-fill"></i> <?= Ui::escape($error) ?></div>
    <?php endif; ?>

    <div class="row g-4 mb-4 fade-in fade-in-delay-1">
        <div class="col-md-6">
            <div class="card-modern">
                <div class="card-header-modern"><i class="bi bi-bar-chart"></i> Statistiques</div>
                <div class="card-body-modern">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <div class="avatar avatar-lg"><?= strtoupper(substr($user['pseudo'], 0, 1)) ?></div>
                        <div>
                            <div style="font-size:1.1rem;font-weight:600;"><?= Ui::escape($user['pseudo']) ?></div>
                            <span class="badge-modern badge-primary"><?= Ui::escape($user['role']) ?></span>
                        </div>
                    </div>
                    <div style="font-size:0.9rem;color:var(--text-muted);">
                        <div class="mb-2"><i class="bi bi-file-earmark"></i> <strong><?= $userStats['total_uploads'] ?></strong> fichiers uploadés</div>
                        <div class="mb-2"><i class="bi bi-hdd"></i> <strong><?= FileManager::formatBytes($userStats['total_size']) ?></strong> utilisés</div>
                        <?php if ($user['created_at']): ?>
                        <div class="mb-2"><i class="bi bi-calendar3"></i> Membre depuis le <strong><?= Ui::formatDate($user['created_at'], 'd/m/Y') ?></strong></div>
                        <?php endif; ?>
                        <?php if ($userStats['last_upload']): ?>
                        <div><i class="bi bi-clock"></i> Dernier upload : <strong><?= Ui::formatDate($userStats['last_upload'], 'd/m/Y H:i') ?></strong></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card-modern">
                <div class="card-header-modern"><i class="bi bi-pie-chart"></i> Par type de fichier</div>
                <div class="card-body-modern">
                    <?php if (empty($userStats['by_extension'])): ?>
                        <p style="color:var(--text-muted);font-size:0.9rem;">Aucun fichier uploadé.</p>
                    <?php else: ?>
                        <?php foreach ($userStats['by_extension'] as $ext): ?>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span style="font-size:0.9rem;"><?= FileManager::getFileIcon($ext['file_extension']) ?> .<?= Ui::escape($ext['file_extension']) ?></span>
                            <span class="badge-modern badge-primary"><?= $ext['count'] ?></span>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="card-modern mb-4 fade-in fade-in-delay-2">
        <div class="card-header-modern"><i class="bi bi-pencil-square"></i> Modifier le pseudo</div>
        <div class="card-body-modern">
            <form method="POST">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="action" value="update_profile">
                <div class="row g-3 align-items-end">
                    <div class="col-md-8">
                        <label class="form-label" style="font-size:0.9rem;">Nouveau pseudo</label>
                        <input type="text" name="new_pseudo" class="form-control-modern" value="<?= Ui::escape($user['pseudo']) ?>" required minlength="3" maxlength="30" pattern="[a-zA-Z0-9_-]+">
                    </div>
                    <div class="col-md-4">
                        <button type="submit" class="btn-modern btn-primary-modern w-100"><i class="bi bi-check-lg"></i> Enregistrer</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="card-modern fade-in fade-in-delay-3">
        <div class="card-header-modern"><i class="bi bi-shield-lock"></i> Changer le mot de passe</div>
        <div class="card-body-modern">
            <form method="POST">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="action" value="change_password">
                <div class="form-group-modern">
                    <label>Mot de passe actuel</label>
                    <input type="password" name="current_password" class="form-control-modern" required>
                </div>
                <div class="form-group-modern">
                    <label>Nouveau mot de passe (12 caractères minimum, 72 octets maximum)</label>
                    <input type="password" name="new_password" class="form-control-modern" required minlength="12" maxlength="72" autocomplete="new-password">
                </div>
                <div class="form-group-modern">
                    <label>Confirmer le nouveau mot de passe</label>
                    <input type="password" name="confirm_new_password" class="form-control-modern" required minlength="12" maxlength="72" autocomplete="new-password">
                </div>
                <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-key"></i> Modifier le mot de passe</button>
            </form>
        </div>
    </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" integrity="sha384-geWF76RCwLtnZ8qwWowPQNguL3RmwHVBC9FhGdlKrxdiJJigb/j/68SIy3Te4Bkz" crossorigin="anonymous"></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


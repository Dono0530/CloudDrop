<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireAdmin();
require_once __DIR__ . '/../includes/FileManager.php';

$fm = new FileManager();
$siteControl = new SiteControl();
$tabLabels = [
    'overview' => 'Vue d’ensemble',
    'files' => 'Stockage',
    'users' => 'Utilisateurs',
    'admins' => 'Administrateurs',
    'bans' => 'Bannissements',
    'activity' => 'Journal d’activité',
    'settings' => 'Disponibilité',
];
$tab = (string)($_GET['tab'] ?? 'overview');
if (!array_key_exists($tab, $tabLabels)) $tab = 'overview';
if ($tab === 'admins' && !Auth::isSuperAdmin()) render_error_page(403);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flashError = '';
    $flashSuccess = '';
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $flashError = 'Jeton CSRF invalide.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'delete_user') {
                if (!Auth::isSuperAdmin()) throw new Exception('Seul le super administrateur peut supprimer un compte.');
                if (!Auth::verifyCurrentPassword((string)($_POST['current_password'] ?? ''))) {
                    throw new Exception(Auth::isSensitivePasswordRateLimited()
                        ? 'Trop de tentatives de confirmation. Réessayez plus tard.'
                        : 'Mot de passe du super administrateur incorrect.');
                }
                $uid = (int)($_POST['user_id'] ?? 0);
                if ($uid <= 0 || $uid === (int)$_SESSION['user_id']) {
                    throw new Exception('Impossible de supprimer ce compte.');
                }
                $db = Database::getInstance();
                $target = $db->fetchOne('SELECT id, pseudo, role FROM users WHERE id = ?', [$uid]);
                if (!$target || $target['role'] === 'super_admin' || strcasecmp($target['pseudo'], 'Dono0530') === 0) {
                    throw new Exception('Ce compte est protégé.');
                }

                $fm->removeUserFilesFromDisk($uid);
                $pdo = $db->getPdo();
                $pdo->beginTransaction();
                try {
                    $db->execute("DELETE FROM share_access_log WHERE share_id IN (SELECT id FROM shares WHERE user_id = ? OR file_id IN (SELECT id FROM files WHERE user_id = ?))", [$uid, $uid]);
                    $db->execute("DELETE FROM share_password_attempts WHERE share_id IN (SELECT id FROM shares WHERE user_id = ? OR file_id IN (SELECT id FROM files WHERE user_id = ?))", [$uid, $uid]);
                    $db->execute("DELETE FROM shares WHERE user_id = ? OR file_id IN (SELECT id FROM files WHERE user_id = ?)", [$uid, $uid]);
                    $db->execute('DELETE FROM folder_shares WHERE owner_id = ? OR recipient_id = ?', [$uid, $uid]);
                    // Replacer à la racine les dossiers d'autres utilisateurs contenus dans les dossiers supprimés.
                    $db->execute(
                        'UPDATE folders AS child
                         JOIN folders AS parent ON child.parent_id = parent.id
                         SET child.parent_id = 0 WHERE parent.user_id = ?',
                        [$uid]
                    );
                    // Préserver à la racine les fichiers des collaborateurs placés dans les dossiers supprimés.
                    $db->execute(
                        'UPDATE files SET folder_id = 0 WHERE user_id <> ? AND folder_id IN (SELECT id FROM folders WHERE user_id = ?)',
                        [$uid, $uid]
                    );
                    $db->execute('DELETE FROM files WHERE user_id = ?', [$uid]);
                    $db->execute('DELETE FROM folders WHERE user_id = ?', [$uid]);
                    $db->execute('DELETE FROM activity_log WHERE user_id = ?', [$uid]);
                    $db->execute('DELETE FROM login_attempts WHERE username = ?', [$target['pseudo']]);
                    $db->execute('DELETE FROM users WHERE id = ?', [$uid]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                $flashSuccess = 'Utilisateur et données associées supprimés.';
            } elseif ($action === 'change_user_role') {
                if (!Auth::isSuperAdmin()) throw new Exception('Action réservée au superadmin.');
                if (!Auth::verifyCurrentPassword((string)($_POST['current_password'] ?? ''))) {
                    throw new Exception(Auth::isSensitivePasswordRateLimited()
                        ? 'Trop de tentatives de confirmation. Réessayez plus tard.'
                        : 'Mot de passe du super administrateur incorrect.');
                }
                $uid = (int)($_POST['user_id'] ?? 0);
                $role = (string)($_POST['role'] ?? '');
                if (!in_array($role, ['user', 'admin'], true)) {
                    throw new Exception('Rôle ou compte invalide.');
                }
                $db = Database::getInstance();
                if ($uid <= 0) {
                    $pseudo = trim((string)($_POST['target_pseudo'] ?? ''));
                    $candidate = $db->fetchOne('SELECT id FROM users WHERE pseudo = ?', [$pseudo]);
                    $uid = (int)($candidate['id'] ?? 0);
                }
                if ($uid <= 0 || $uid === (int)$_SESSION['user_id']) throw new Exception('Rôle ou compte invalide.');
                $target = $db->fetchOne('SELECT id, pseudo, role FROM users WHERE id = ?', [$uid]);
                if (!$target || $target['role'] === 'super_admin' || strcasecmp($target['pseudo'], 'Dono0530') === 0) {
                    throw new Exception('Le superadmin est protégé.');
                }
                $db->execute('UPDATE users SET role = ? WHERE id = ?', [$role, $uid]);
                $db->execute(
                    'INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())',
                    [(int)$_SESSION['user_id'], 'admin_user_role', 'Rôle mis à jour pour le compte #' . $uid . ' : ' . $role, clouddrop_client_ip()]
                );
                $flashSuccess = 'Rôle du compte mis à jour.';
            } elseif ($action === 'set_user_storage_quota') {
                if ($tab !== 'files') throw new Exception('Cette action est réservée à la page Stockage.');
                $uid = (int)($_POST['user_id'] ?? 0);
                $quotaInput = is_string($_POST['quota_gb'] ?? null) ? trim($_POST['quota_gb']) : '';
                $quotaBytes = null;
                $quotaLabel = 'quota global';
                if ($quotaInput !== '') {
                    $normalizedQuota = str_replace(',', '.', $quotaInput);
                    if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D', $normalizedQuota)) {
                        throw new Exception('Saisissez un quota en Go valide, ou laissez le champ vide pour le quota global.');
                    }
                    $quotaGb = (float)$normalizedQuota;
                    if ($quotaGb < 0.1 || $quotaGb > 1000000) {
                        throw new Exception('Le quota doit être compris entre 0,1 et 1 000 000 Go.');
                    }
                    $quotaBytes = (int)round($quotaGb * 1024 * 1024 * 1024);
                    $quotaLabel = number_format($quotaGb, 2, ',', ' ') . ' Go';
                }
                $db = Database::getInstance();
                $target = $db->fetchOne('SELECT id FROM users WHERE id = ?', [$uid]);
                if (!$target) throw new Exception('Compte introuvable.');
                $db->execute('UPDATE users SET storage_quota_bytes = ? WHERE id = ?', [$quotaBytes, $uid]);
                $db->execute(
                    'INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())',
                    [(int)$_SESSION['user_id'], 'admin_user_storage_quota', 'Quota de stockage du compte #' . $uid . ' défini à ' . $quotaLabel, clouddrop_client_ip()]
                );
                $flashSuccess = 'Quota de stockage mis à jour : ' . $quotaLabel . '.';
            } elseif ($action === 'ban_user' || $action === 'change_ban') {
                $uid = (int)($_POST['user_id'] ?? 0);
                $target = Database::getInstance()->fetchOne('SELECT id, pseudo, role FROM users WHERE id = ?', [$uid]);
                $duration = (string)($_POST['duration'] ?? '');
                $durations = ['3600' => 3600, '86400' => 86400, '604800' => 604800, '2592000' => 2592000, 'permanent' => 0];
                $targetAllowed = $target && $target['role'] !== 'super_admin'
                    && strcasecmp($target['pseudo'], 'Dono0530') !== 0
                    && ($target['role'] === 'user' || Auth::isSuperAdmin());
                if (!$targetAllowed || !isset($durations[$duration])) {
                    throw new Exception('Compte ou durée de bannissement invalide.');
                }
                $reason = trim((string)($_POST['ban_reason'] ?? ''));
                $reason = function_exists('mb_substr') ? mb_substr($reason, 0, 255, 'UTF-8') : substr($reason, 0, 255);
                $seconds = $durations[$duration];
                $bannedUntil = $seconds > 0 ? gmdate('Y-m-d H:i:s', time() + $seconds) : null;
                Database::getInstance()->execute(
                    "UPDATE users SET is_banned = 1, banned_until = ?, ban_reason = ? WHERE id = ? AND role <> 'super_admin' AND LOWER(pseudo) <> 'dono0530'",
                    [$bannedUntil, $reason !== '' ? $reason : null, $uid]
                );
                Database::getInstance()->execute(
                    'INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())',
                    [(int)$_SESSION['user_id'], 'admin_user_ban', 'Bannissement de l’utilisateur #' . $uid . ($reason !== '' ? ' : ' . $reason : ''), clouddrop_client_ip()]
                );
                $flashSuccess = $action === 'change_ban' ? 'Bannissement modifié.' : ($seconds > 0 ? 'Bannissement temporaire appliqué.' : 'Bannissement permanent appliqué.');
            } elseif ($action === 'unban_user') {
                $uid = (int)($_POST['user_id'] ?? 0);
                $db = Database::getInstance();
                $target = $db->fetchOne('SELECT id, pseudo, role FROM users WHERE id = ?', [$uid]);
                $targetAllowed = $target && $target['role'] !== 'super_admin'
                    && strcasecmp($target['pseudo'], 'Dono0530') !== 0
                    && ($target['role'] === 'user' || Auth::isSuperAdmin());
                if (!$targetAllowed) throw new Exception('Compte non autorisé.');
                $db->execute("UPDATE users SET is_banned = 0, banned_until = NULL, ban_reason = NULL WHERE id = ? AND role <> 'super_admin' AND LOWER(pseudo) <> 'dono0530'", [$uid]);
                $db->execute(
                    'INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())',
                    [(int)$_SESSION['user_id'], 'admin_user_unban', 'Levée du bannissement du compte #' . $uid, clouddrop_client_ip()]
                );
                $flashSuccess = 'Bannissement levé.';
            } elseif ($action === 'save_controls') {
                $siteControl->saveSettings([
                    'maintenance_mode' => ($_POST['maintenance_mode'] ?? '0') === '1',
                    'uploads_disabled' => ($_POST['uploads_disabled'] ?? '0') === '1',
                    'downloads_disabled' => ($_POST['downloads_disabled'] ?? '0') === '1',
                    'block_elevated_share_links' => ($_POST['block_elevated_share_links'] ?? '0') === '1',
                    'maintenance_message' => (string)($_POST['maintenance_message'] ?? ''),
                ]);
                Database::getInstance()->execute(
                    'INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())',
                    [(int)$_SESSION['user_id'], 'admin_site_controls', 'Réglages de disponibilité du site modifiés', clouddrop_client_ip()]
                );
                $flashSuccess = 'Réglages du site enregistrés.';
            } else {
                throw new Exception('Action inconnue.');
            }
        } catch (Throwable $e) {
            $flashError = $e->getMessage();
        }
    }
    if ($flashSuccess !== '') Ui::setFlash('success', $flashSuccess);
    if ($flashError !== '') Ui::setFlash('error', $flashError);
    $query = http_build_query(['tab' => $tab]);
    header('Location: /admin/index.php?' . $query);
    exit;
}

$flashMarkup = Ui::renderFlashMessages();

$db = Database::getInstance();
$globalStats = $tab === 'overview' ? $fm->getGlobalStats() : ['total_files' => 0, 'total_size' => 0, 'total_users' => 0, 'top_uploaders' => []];
$activity = in_array($tab, ['overview', 'activity'], true) ? $fm->getRecentActivity(30) : [];
$users = $db->fetchAll("SELECT u.id, u.pseudo, u.role, u.is_banned, u.banned_until, u.ban_reason, u.created_at,
    COUNT(f.id) AS file_count, COALESCE(SUM(f.file_size), 0) AS total_size,
    CASE WHEN u.banned_until IS NULL THEN NULL ELSE GREATEST(TIMESTAMPDIFF(SECOND, NOW(), u.banned_until), 0) END AS ban_seconds_remaining
    FROM users u LEFT JOIN files f ON u.id = f.user_id AND f.deleted_at IS NULL
    GROUP BY u.id, u.pseudo, u.role, u.is_banned, u.banned_until, u.ban_reason, u.created_at ORDER BY u.id");
$storageUsers = $tab === 'files' ? $db->fetchAll("SELECT u.id, u.pseudo, u.role, u.storage_quota_bytes, COUNT(f.id) AS file_count, COALESCE(SUM(f.file_size), 0) AS total_size, MAX(f.uploaded_at) AS last_upload
    FROM users u LEFT JOIN files f ON u.id = f.user_id AND f.deleted_at IS NULL
    GROUP BY u.id, u.pseudo, u.role, u.storage_quota_bytes ORDER BY total_size DESC, u.id ASC") : [];
$storageAudit = $tab === 'files' ? $fm->auditStorage() : ['checked' => 0, 'missing' => []];
$missingByUser = [];
foreach ($storageAudit['missing'] as $missingFile) {
    $ownerId = (int)$missingFile['user_id'];
    $missingByUser[$ownerId] = ($missingByUser[$ownerId] ?? 0) + 1;
}
$activeBans = array_values(array_filter($users, static function (array $u): bool {
    return ($u['role'] === 'user' || Auth::isSuperAdmin()) && !empty($u['is_banned'])
        && (empty($u['banned_until']) || (int)($u['ban_seconds_remaining'] ?? 0) > 0);
}));
$banCandidates = array_values(array_filter($users, static function (array $u): bool {
    $canManageRole = $u['role'] === 'user' || (Auth::isSuperAdmin() && $u['role'] === 'admin');
    return $canManageRole && (empty($u['is_banned'])
        || (!empty($u['banned_until']) && (int)($u['ban_seconds_remaining'] ?? 0) <= 0));
}));
$controls = $siteControl->settings();
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= Ui::themeBootstrap() ?>
    <title><?= Ui::escape($tabLabels[$tab]) ?> - Administration CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<main class="container-fluid px-3 px-md-4 py-4 admin-page">
    <div class="page-header fade-in">
        <h1><i class="bi bi-gear-fill" aria-hidden="true"></i> Administration</h1>
        <p>Gérez le service depuis des sections séparées et adaptées à votre écran.</p>
    </div>

    <?= $flashMarkup ?>

    <?php require __DIR__ . '/../includes/AdminNavigation.php'; ?>
    <?php require __DIR__ . '/views/' . $tab . '.php'; ?>
</main>
<?php require __DIR__ . '/../includes/SuperAdminPasswordModal.php'; ?>
<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php if ($tab === 'admins'): ?><script src="<?= Ui::asset('/js/admin-autocomplete.js') ?>" defer></script><?php endif; ?>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>

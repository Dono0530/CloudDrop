<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireAdmin();
require_once __DIR__ . '/../includes/FileManager.php';

$fm = new FileManager();
$siteControl = new SiteControl();
$tabLabels = [
    'overview' => 'Vue d’ensemble',
    'files' => 'Fichiers',
    'users' => 'Utilisateurs',
    'bans' => 'Bannissements',
    'activity' => 'Journal d’activité',
    'settings' => 'Disponibilité',
];
$tab = (string)($_GET['tab'] ?? 'overview');
if (!array_key_exists($tab, $tabLabels)) $tab = 'overview';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flashError = '';
    $flashSuccess = '';
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $flashError = 'Jeton CSRF invalide.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'delete_file') {
                $fm->deleteFile((int)($_POST['file_id'] ?? 0), (int)$_SESSION['user_id'], true);
                $flashSuccess = 'Fichier supprimé.';
            } elseif ($action === 'delete_user') {
                $uid = (int)($_POST['user_id'] ?? 0);
                if ($uid === (int)$_SESSION['user_id']) {
                    throw new Exception('Impossible de supprimer votre propre compte.');
                }
                $db = Database::getInstance();
                $target = $db->fetchOne('SELECT id, pseudo FROM users WHERE id = ?', [$uid]);
                if (!$target) throw new Exception('Utilisateur introuvable.');
                $fm->removeUserFilesFromDisk($uid);
                $db->execute("UPDATE files SET deleted_at = NOW(), deleted_by = ? WHERE user_id = ? AND deleted_at IS NULL", [(int)$_SESSION['user_id'], $uid]);
                $db->execute('DELETE FROM users WHERE id = ?', [$uid]);
                $flashSuccess = 'Utilisateur supprimé.';
            } elseif ($action === 'ban_user' || $action === 'change_ban') {
                $uid = (int)($_POST['user_id'] ?? 0);
                $target = Database::getInstance()->fetchOne('SELECT id, role FROM users WHERE id = ?', [$uid]);
                $duration = (string)($_POST['duration'] ?? '');
                $durations = ['3600' => 3600, '86400' => 86400, '604800' => 604800, '2592000' => 2592000, 'permanent' => 0];
                if (!$target || $target['role'] !== 'user' || !isset($durations[$duration])) {
                    throw new Exception('Utilisateur ou durée de bannissement invalide.');
                }
                $reason = trim((string)($_POST['ban_reason'] ?? ''));
                $reason = function_exists('mb_substr') ? mb_substr($reason, 0, 255, 'UTF-8') : substr($reason, 0, 255);
                $seconds = $durations[$duration];
                $untilSql = $seconds > 0 ? 'DATE_ADD(NOW(), INTERVAL ' . $seconds . ' SECOND)' : 'NULL';
                Database::getInstance()->execute(
                    "UPDATE users SET is_banned = 1, banned_until = {$untilSql}, ban_reason = ? WHERE id = ? AND role = 'user'",
                    [$reason !== '' ? $reason : null, $uid]
                );
                Database::getInstance()->execute(
                    'INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())',
                    [(int)$_SESSION['user_id'], 'admin_user_ban', 'Bannissement de l’utilisateur #' . $uid . ($reason !== '' ? ' : ' . $reason : ''), clouddrop_client_ip()]
                );
                $flashSuccess = $action === 'change_ban' ? 'Bannissement modifié.' : ($seconds > 0 ? 'Bannissement temporaire appliqué.' : 'Bannissement permanent appliqué.');
            } elseif ($action === 'unban_user') {
                $uid = (int)($_POST['user_id'] ?? 0);
                Database::getInstance()->execute("UPDATE users SET is_banned = 0, banned_until = NULL, ban_reason = NULL WHERE id = ? AND role = 'user'", [$uid]);
                Database::getInstance()->execute(
                    'INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())',
                    [(int)$_SESSION['user_id'], 'admin_user_unban', 'Levée du bannissement de l’utilisateur #' . $uid, clouddrop_client_ip()]
                );
                $flashSuccess = 'Bannissement levé.';
            } elseif ($action === 'save_controls') {
                $siteControl->saveSettings([
                    'maintenance_mode' => ($_POST['maintenance_mode'] ?? '0') === '1',
                    'uploads_disabled' => ($_POST['uploads_disabled'] ?? '0') === '1',
                    'downloads_disabled' => ($_POST['downloads_disabled'] ?? '0') === '1',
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
    if ($flashSuccess !== '') $_SESSION['flash_success'] = $flashSuccess;
    if ($flashError !== '') $_SESSION['flash_error'] = $flashError;
    $query = http_build_query(['tab' => $tab]);
    header('Location: /admin/index.php?' . $query);
    exit;
}

$flashSuccess = (string)($_SESSION['flash_success'] ?? '');
$flashError = (string)($_SESSION['flash_error'] ?? '');
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$files = $fm->getFiles(['limit' => 100]);
$globalStats = $fm->getGlobalStats();
$activity = $fm->getRecentActivity(30);
$db = Database::getInstance();
$users = $db->fetchAll("SELECT u.id, u.pseudo, u.role, u.is_banned, u.banned_until, u.ban_reason, u.created_at,
    COUNT(f.id) AS file_count, COALESCE(SUM(f.file_size), 0) AS total_size,
    CASE WHEN u.banned_until IS NULL THEN NULL ELSE GREATEST(TIMESTAMPDIFF(SECOND, NOW(), u.banned_until), 0) END AS ban_seconds_remaining,
    CASE WHEN u.banned_until IS NULL THEN NULL ELSE DATE_FORMAT(u.banned_until, '%d/%m/%Y à %H:%i') END AS ban_until_display
    FROM users u LEFT JOIN files f ON u.id = f.user_id AND f.deleted_at IS NULL
    GROUP BY u.id, u.pseudo, u.role, u.is_banned, u.banned_until, u.ban_reason, u.created_at ORDER BY u.id");
$activeBans = array_values(array_filter($users, static function (array $u): bool {
    return $u['role'] === 'user' && !empty($u['is_banned'])
        && (empty($u['banned_until']) || (int)($u['ban_seconds_remaining'] ?? 0) > 0);
}));
$banCandidates = array_values(array_filter($users, static function (array $u): bool {
    return $u['role'] === 'user' && (empty($u['is_banned'])
        || (!empty($u['banned_until']) && (int)($u['ban_seconds_remaining'] ?? 0) <= 0));
}));
$controls = $siteControl->settings();
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($tabLabels[$tab], ENT_QUOTES, 'UTF-8') ?> — Administration CloudDrop</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/css/modern.css?v=20261201-1">
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<main class="container-fluid px-3 px-md-4 py-4 admin-page">
    <div class="page-header fade-in">
        <h1><i class="bi bi-gear-fill" aria-hidden="true"></i> Administration</h1>
        <p>Gérez le service depuis des sections séparées et adaptées à votre écran.</p>
    </div>

    <?php if ($flashSuccess !== ''): ?>
        <div class="alert-modern alert-success-modern fade-in" role="status"><i class="bi bi-check-circle-fill"></i> <?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
        <div class="alert-modern alert-danger-modern fade-in" role="alert"><i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php require __DIR__ . '/../includes/AdminNavigation.php'; ?>
    <?php require __DIR__ . '/views/' . $tab . '.php'; ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="/js/theme.js?v=20261125-1"></script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>

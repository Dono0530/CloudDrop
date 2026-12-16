<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireLogin();

require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/Avatar.php';

$fm = new FileManager();
$userId = $_SESSION['user_id'];
$userStats = $fm->getUserStats($userId);
$myFiles = $fm->getFiles(['visible_to_user_id' => $userId, 'limit' => 20]);
$storageUsed = (int)$userStats['total_size'];
$storageQuota = $fm->getUserStorageQuota((int)$userId);

$search = trim($_GET['q'] ?? '');
$sort = $_GET['sort'] ?? 'date_desc';
if ($search) {
    $myFiles = $fm->getFiles(['visible_to_user_id' => $userId, 'search' => $search, 'sort' => $sort, 'limit' => 50]);
}
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <title>Dashboard - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>

<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>

<main class="container-fluid px-4 py-4 personal-page">
    <?= Ui::renderFlashMessages() ?>
    <header class="desk-heading">
        <div>
            <span>Tableau de bord</span>
            <h1><?= Avatar::render($siteHeaderUser['avatar_filename'] ?? null, (int)$userId, (string)$_SESSION['username'], 'avatar desk-avatar') ?> Bonjour, <?= Ui::escape($_SESSION['username']) ?></h1>
        </div>
        <a class="btn-modern btn-primary-modern" href="/php/upload.php"><i class="bi bi-cloud-arrow-up"></i> Importer</a>
    </header>
    <div class="desk-layout">
        <section class="desk-files">
            <div class="card-modern">
                <div class="card-header-modern">
                    <i class="bi bi-folder2"></i> <?= $search ? 'Résultats' : 'Fichiers récents' ?>
                    <div class="ms-auto d-flex gap-2">
                        <form method="GET" class="d-flex gap-2">
                            <div class="search-bar">
                                <span class="search-icon"><i class="bi bi-search"></i></span>
                                <input type="text" name="q" class="form-control-modern" aria-label="Rechercher dans mes fichiers"
                                       placeholder="Rechercher un fichier…" value="<?= Ui::escape($search) ?>">
                            </div>
                        </form>
                        <a href="/php/download.php" class="btn-modern btn-outline-modern btn-sm">Tout voir</a>
                    </div>
                </div>
                <div class="card-body-modern p-0">
                    <?php if (empty($myFiles)): ?>
                        <div class="empty-state">
                            <i class="bi bi-inbox empty-icon" style="font-size:3.5rem;color:var(--text-muted);"></i>
                            <h3>Aucun fichier</h3>
                            <p><?= $search ? 'Essayez un autre nom.' : 'Importez votre premier fichier.' ?></p>
                            <a href="/php/upload.php" class="btn-modern btn-primary-modern mt-3"><i class="bi bi-cloud-arrow-up"></i> Importer un fichier</a>
                        </div>
                    <?php else: ?>
                        <div style="overflow-x:auto;">
                            <table class="table-modern">
                                <thead>
                                    <tr><th>Fichier</th><th>Taille</th><th>Date</th><th>Actions</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($myFiles as $file): ?>
                                    <tr class="<?= empty($file['storage_available']) ? 'file-row-unavailable' : '' ?>">
                                        <td>
                                            <div class="file-name">
                                                <span class="icon"><?= FileManager::getFileIcon($file['file_extension']) ?></span>
                                                <?= Ui::escape($file['original_name']) ?>
                                                <?php if (($file['risk_level'] ?? 'normal') === 'elevated'): ?><span class="file-risk-badge"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> Exécutable / Script / Archive</span><?php endif; ?>
                                                <span class="file-not-analyzed">Aucun antivirus n’a analysé ce fichier. Vérifiez-le avant de l’ouvrir ou de le partager.</span>
                                                <?php if (empty($file['storage_available'])): ?>
                                                    <span class="badge-modern badge-warning file-availability"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Indisponible</span>
                                                <?php endif; ?>
                                                <?php if (preg_match('/^[a-f0-9]{64}$/D', (string)($file['sha256'] ?? ''))): ?><details class="file-hash-details"><summary>SHA-256</summary><code><?= Ui::escape((string)$file['sha256']) ?></code></details><?php endif; ?>
                                            </div>
                                        </td>
                                        <td><?= FileManager::formatBytes($file['file_size']) ?></td>
                                        <td><?= Ui::formatDate($file['uploaded_at'], 'd/m/Y H:i') ?></td>
                                        <td>
                                            <div class="d-flex gap-1">
                                                <?php if (!empty($file['storage_available']) && $fm->isPreviewable($file['file_extension'], $file['mime_type'] ?? null)): ?>
                                                <a href="/php/preview.php?id=<?= $file['id'] ?>" class="btn-modern btn-outline-modern btn-sm" title="Aperçu"><i class="bi bi-eye"></i></a>
                                                <?php endif; ?>
                                                <?php if (!empty($file['storage_available'])): ?>
                                                    <a href="/php/download_file.php?id=<?= $file['id'] ?>" class="btn-modern btn-outline-modern btn-sm" title="Télécharger"><i class="bi bi-download"></i></a>
                                                    <button type="button" class="btn-modern btn-outline-modern btn-sm" title="Partager" data-share-file data-file-id="<?= (int)$file['id'] ?>" data-file-name="<?= Ui::escape($file['original_name']) ?>" data-file-risk="<?= ($file['risk_level'] ?? 'normal') === 'elevated' ? 'elevated' : 'normal' ?>"><i class="bi bi-share"></i></button>
                                                <?php endif; ?>
                                                <form method="POST" action="/php/actions.php" data-confirm="Supprimer ce fichier ?" data-confirm-title="Supprimer le fichier" data-confirm-tone="danger" data-confirm-button="Supprimer" style="display:inline;">
                                                    <?= Auth::csrfField() ?>
                                                    <input type="hidden" name="action" value="delete_file">
                                                    <input type="hidden" name="file_id" value="<?= $file['id'] ?>">
                                                    <button type="submit" class="btn-modern btn-ghost btn-sm" title="Supprimer"><i class="bi bi-trash3" style="color:var(--danger);"></i></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <aside class="desk-side" aria-label="Résumé du compte">
            <section class="card-modern desk-usage">
                <h2><i class="bi bi-hdd"></i> Mon stockage</h2>
                <strong><?= FileManager::formatBytes($storageUsed) ?></strong> sur <?= FileManager::formatBytes($storageQuota) ?>
                <progress aria-label="Stockage utilisé" max="<?= $storageQuota ?>" value="<?= min($storageUsed, $storageQuota) ?>"></progress>
                <p><?= (int)$userStats['total_uploads'] ?> fichier<?= (int)$userStats['total_uploads'] === 1 ? '' : 's' ?> · <?= FileManager::formatBytes(max(0, $storageQuota - $storageUsed)) ?> disponibles</p>
                <a href="/php/profile.php#storageTitle">Détails du stockage <i class="bi bi-arrow-right"></i></a>
            </section>
            <a class="card-modern desk-shares" href="/php/shares.php"><i class="bi bi-link-45deg"></i> Gérer mes partages <i class="bi bi-chevron-right"></i></a>
            <div class="card-modern">
                <div class="card-header-modern"><i class="bi bi-lightning-charge"></i> Activité récente</div>
                <div class="card-body-modern">
                    <?php $activity = $fm->getRecentActivityForUser((int)$userId, 8); if (empty($activity)): ?>
                        <p style="color:var(--text-muted);font-size:0.9rem;">Aucune activité.</p>
                    <?php else: ?>
                        <?php foreach ($activity as $act): ?>
                        <div class="activity-item">
                            <div class="activity-dot <?= in_array($act['action'], ['upload', 'delete', 'login', 'logout'], true) ? $act['action'] : 'unknown' ?>"></div>
                            <div class="desk-event">
                                <div style="font-size:0.85rem;">
                                    <strong><?= Ui::escape($act['pseudo'] ?? 'Inconnu') ?></strong>
                                    <?php $labels = ['upload' => 'a importé', 'delete' => 'a supprimé', 'login' => 's\'est connecté', 'logout' => 's\'est déconnecté']; echo Ui::escape($labels[$act['action']] ?? $act['action']); ?>
                                </div>
                                <?php if ($act['details']): ?>
                                    <div style="font-size:0.78rem;color:var(--text-muted);"><?= Ui::escape($act['details']) ?></div>
                                <?php endif; ?>
                                <div style="font-size:0.75rem;color:var(--text-muted);"><?= Ui::formatDate($act['created_at'], 'd/m H:i') ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </aside>
    </div>
</main>

<?php
$showShareOptions = false;
require __DIR__ . '/../includes/ShareModal.php';
?>

<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/share-expiry.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/share-modal.js') ?>" defer></script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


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
                                                <span class="file-not-analyzed"><?= FileScan::label($file) ?></span>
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
                                                <?php if (!empty($file['storage_available']) && FileScan::clean($file) && $fm->isPreviewable($file['file_extension'], $file['mime_type'] ?? null)): ?>
                                                <a href="/php/preview.php?id=<?= $file['id'] ?>" class="btn-modern btn-outline-modern btn-sm" title="Aperçu"><i class="bi bi-eye"></i></a>
                                                <?php endif; ?>
                                                <?php if (!empty($file['storage_available'])): ?>
                                                    <a href="/php/download_file.php?id=<?= $file['id'] ?>" class="btn-modern btn-outline-modern btn-sm" title="Télécharger"><i class="bi bi-download"></i></a>
                                                    <?php if (FileScan::shareable($file)): ?>
                                                    <button type="button" class="btn-modern btn-outline-modern btn-sm" title="Partager" data-share-file data-file-id="<?= (int)$file['id'] ?>" data-file-name="<?= Ui::escape($file['original_name']) ?>" data-file-risk="<?= ($file['risk_level'] ?? 'normal') === 'elevated' ? 'elevated' : 'normal' ?>"><i class="bi bi-share"></i></button>
                                                    <?php endif; ?>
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

<!-- Modal Partage -->
<div class="modal fade" id="shareModal" tabindex="-1">
    <div class="modal-dialog modal-modern">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-share"></i> Partager le fichier</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p id="shareFileName" style="font-weight:500;"></p>
                <p id="shareRiskWarning" class="alert-modern alert-warning-modern" hidden>Le partage nécessite une analyse antivirus terminée. En créant le lien, tu assumes la responsabilité de sa diffusion.</p>
                <div class="share-expiry-picker" data-share-expiry-picker>
                    <div class="share-expiry-mode" aria-label="Type d'expiration">
                        <button type="button" data-expiry-mode="preset"><i class="bi bi-lightning-charge"></i> Durées rapides</button>
                        <button type="button" data-expiry-mode="custom"><i class="bi bi-calendar-event"></i> Date précise</button>
                    </div>
                    <div data-expiry-panel="preset">
                        <label for="shareExpiry">Durée de validité</label>
                        <select id="shareExpiry" class="form-control-modern">
                            <option value="1">1 heure</option>
                            <option value="24" selected>24 heures</option>
                            <option value="168">7 jours</option>
                            <option value="720">30 jours</option>
                        </select>
                    </div>
                    <div data-expiry-panel="custom" hidden>
                        <label for="shareCustomExpiry">Date et heure de fin</label>
                        <div class="share-expiry-date-field"><i class="bi bi-calendar2-week" aria-hidden="true"></i><input type="datetime-local" id="shareCustomExpiry" class="form-control-modern" aria-describedby="shareCustomExpiryHelp" disabled></div>
                        <small id="shareCustomExpiryHelp">Choisis l’instant exact où le lien doit expirer.</small>
                    </div>
                </div>
                <div id="shareResult" style="display:none;">
                    <label style="font-size:0.85rem;font-weight:500;margin-bottom:0.3rem;display:block;">Lien de partage</label>
                    <div class="share-result-row">
                        <input type="text" id="shareLink" class="form-control-modern" readonly aria-label="Lien de partage créé">
                        <button type="button" class="btn-modern btn-primary-modern share-result-copy" data-copy-share-link title="Copier le lien">
                            <i class="bi bi-clipboard" aria-hidden="true"></i><span>Copier</span>
                        </button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-modern btn-ghost" data-bs-dismiss="modal">Fermer</button>
                <button type="button" class="btn-modern btn-primary-modern" id="shareBtn" data-create-share><i class="bi bi-link-45deg"></i> Générer le lien</button>
            </div>
        </div>
    </div>
</div>

<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/share-expiry.js') ?>" defer></script>
<script<?= Ui::cspNonceAttribute() ?>>
let shareFileId = 0;
let shareFileIsElevated = false;
function formatLocalDateTimeInput(date) {
    const pad = value => String(value).padStart(2, '0');
    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()) + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
}
function shareFile(id, name, isElevated = false) {
    shareFileId = id;
    shareFileIsElevated = Boolean(isElevated);
    document.getElementById('shareFileName').textContent = name;
    document.getElementById('shareRiskWarning').hidden = !shareFileIsElevated;
    document.getElementById('shareResult').style.display = 'none';
    document.getElementById('shareBtn').disabled = false;
    const customExpiry = document.getElementById('shareCustomExpiry');
    customExpiry.value = '';
    const minimum = new Date();
    minimum.setMinutes(minimum.getMinutes() + 6);
    customExpiry.min = formatLocalDateTimeInput(minimum);
    const maximum = new Date();
    maximum.setFullYear(maximum.getFullYear() + 1);
    customExpiry.max = formatLocalDateTimeInput(maximum);
    customExpiry.closest('[data-share-expiry-picker]').querySelector('[data-expiry-mode=preset]').click();
    new bootstrap.Modal(document.getElementById('shareModal')).show();
}
async function createShare() {
    const invalidTime = document.querySelector('#shareModal .date-clock input:invalid');
    if (invalidTime) { invalidTime.reportValidity(); return; }
    if (shareFileIsElevated) {
        const confirmed = await window.CloudDropDialogs.confirm('Le partage nécessite une analyse antivirus terminée. En créant ce lien, tu assumes la responsabilité de sa diffusion. Continuer ?', {
            title: 'Confirmer le partage',
            tone: 'danger',
            confirmText: 'Créer le lien',
        });
        if (!confirmed) return;
    }
    const btn = document.getElementById('shareBtn');
    btn.disabled = true;
    const fd = new FormData();
    fd.append('action', 'create_share');
    fd.append('file_id', shareFileId);
    fd.append('expiry_hours', document.getElementById('shareExpiry').value);
    const end = document.getElementById('shareCustomExpiry');
    fd.append('custom_expiry_at', end.disabled ? '' : end.value);
    fd.append('_csrf_token', '<?= $_SESSION[CSRF_TOKEN_NAME] ?? '' ?>');
    const res = await fetch('/php/actions.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
        const shareUrl = getAbsoluteShareUrl(data.url);
        if (!shareUrl) {
            showToast('Le lien créé est invalide. Réessayez.', 'error');
            btn.disabled = false;
            return;
        }
        document.getElementById('shareLink').value = shareUrl;
        document.getElementById('shareResult').style.display = 'block';
        showToast('Lien de partage créé', 'success');
    } else {
        showToast(data.error || 'Erreur', 'error');
    }
    btn.disabled = false;
}
function getAbsoluteShareUrl(rawUrl) {
    try {
        const url = new URL(String(rawUrl || ''), window.location.origin);
        return url.origin === window.location.origin ? url.href : '';
    } catch (_) {
        return '';
    }
}
function copyShareLink() {
    const input = document.getElementById('shareLink');
    input.select();
    navigator.clipboard.writeText(input.value);
    showToast('Lien copié !', 'success');
}
document.querySelectorAll('[data-share-file]').forEach(button => {
    button.addEventListener('click', () => shareFile(
        Number(button.dataset.fileId),
        button.dataset.fileName || '',
        button.dataset.fileRisk === 'elevated'
    ));
});
document.querySelector('[data-create-share]')?.addEventListener('click', createShare);
document.querySelector('[data-copy-share-link]')?.addEventListener('click', copyShareLink);
</script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


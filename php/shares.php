<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireLogin();
require_once __DIR__ . '/../includes/FileManager.php';

$fm = new FileManager();
$userId = (int)$_SESSION['user_id'];
$shares = $fm->getUserShares($userId);
$folderShares = $fm->getFolderSharesForUser($userId);
$flashMarkup = Ui::renderFlashMessages();
$durations = [1 => '1 heure', 24 => '24 heures', 168 => '7 jours', 720 => '30 jours'];
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mes liens de partage - CloudDrop</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous" rel="stylesheet">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
    <style>
        .share-link-row { min-width: 250px; }
        .share-link-row code { overflow-wrap:anywhere; }
        .share-actions { min-width: 250px; }
        .share-actions form { display:inline-flex; gap:.4rem; align-items:center; }
        @media (max-width: 640px) { .share-actions form { display:flex; margin-bottom:.4rem; } }
    </style>
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<main class="container-fluid px-4 py-4">
    <div class="page-header fade-in">
        <h1><i class="bi bi-link-45deg"></i> Mes liens de partage</h1>
        <p>Gérez vos liens de fichiers et les accès nominatifs aux dossiers.</p>
    </div>
    <?= $flashMarkup ?>

    <div class="card-modern">
        <div class="card-body-modern p-0">
            <?php if (empty($shares)): ?>
                <div class="empty-state">
                    <i class="bi bi-link-45deg" style="font-size:3rem;color:var(--text-muted);display:block;margin-bottom:1rem;"></i>
                    <h3>Aucun lien de partage</h3>
                    <p>Créez un lien depuis la page Fichiers à l'aide du bouton de partage.</p>
                    <a href="/php/download.php" class="btn-modern btn-primary-modern"><i class="bi bi-folder2-open"></i> Mes fichiers</a>
                </div>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table class="table-modern">
                        <thead><tr><th>Fichier</th><th>Lien</th><th>Temps restant</th><th>Protection et activité</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($shares as $share): ?>
                            <?php $fileDeleted = !empty($share['file_deleted_at']) || empty($share['original_name']); ?>
                            <tr>
                                <td>
                                    <div class="file-name">
                                        <span class="icon"><?= FileManager::getFileIcon($share['file_extension'] ?? '') ?></span>
                                        <span><?= Ui::escape($fileDeleted ? 'Fichier supprimé' : $share['original_name']) ?></span>
                                    </div>
                                    <?php if (!$fileDeleted): ?><small style="color:var(--text-muted);"><?= FileManager::formatBytes((int)$share['file_size']) ?></small><?php endif; ?>
                                </td>
                                <td class="share-link-row">
                                    <?php if (!$fileDeleted): ?>
                                        <a href="/php/share.php?token=<?= rawurlencode($share['token']) ?>" target="_blank" rel="noopener noreferrer">Ouvrir le lien</a>
                                        <button type="button" class="btn-modern btn-outline-modern btn-sm ms-1" data-token="<?= Ui::escape($share['token']) ?>" onclick="copyShareLink(this)" title="Copier le lien"><i class="bi bi-clipboard"></i></button>
                                    <?php else: ?><span style="color:var(--text-muted);">Lien indisponible</span><?php endif; ?>
                                </td>
                                <td>
                                    <span class="share-countdown" data-expires="<?= (int)strtotime($share['expires_at']) ?>">
                                        <?= strtotime($share['expires_at']) > time() ? 'Calcul…' : 'Expiré' ?>
                                    </span>
                                    <div><small style="color:var(--text-muted);">Échéance : <?= Ui::formatDate($share['expires_at'], 'd/m/Y H:i') ?></small></div>
                                </td>
                                <td>
                                    <?php if (!$fileDeleted): ?>
                                    <form method="POST" action="/php/actions.php" class="mb-2">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="update_share_settings">
                                        <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                        <label class="form-label" style="font-size:.8rem;">Limite de téléchargements</label>
                                        <select name="download_limit" class="form-control-modern mb-2">
                                            <option value="" <?= $share['download_limit'] === null ? 'selected' : '' ?>>Illimité</option>
                                            <?php foreach ([1, 5, 10, 25, 50, 100] as $limit): ?>
                                                <option value="<?= $limit ?>" <?= (int)$share['download_limit'] === $limit ? 'selected' : '' ?>><?= $limit ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <small style="color:var(--text-muted);display:block;margin-bottom:.4rem;">
                                            <?= (int)$share['download_count'] ?> téléchargement(s) effectué(s)
                                            <?= !empty($share['password_protected']) ? ' · Mot de passe actif' : ' · Sans mot de passe' ?>
                                        </small>
                                        <input type="password" name="share_password" class="form-control-modern mb-2" minlength="8" maxlength="128" autocomplete="new-password" placeholder="Nouveau mot de passe (facultatif)">
                                        <?php if (!empty($share['password_protected'])): ?>
                                            <label style="font-size:.8rem;display:block;margin-bottom:.5rem;">
                                                <input type="checkbox" name="remove_password" value="1"> Retirer le mot de passe
                                            </label>
                                        <?php endif; ?>
                                        <button type="submit" class="btn-modern btn-outline-modern btn-sm">Enregistrer la protection</button>
                                    </form>
                                    <?php endif; ?>
                                    <details>
                                        <summary>Historique des accès</summary>
                                        <?php $accessLogs = $fm->getShareAccessLogs((int)$share['id'], $userId); ?>
                                        <?php if (empty($accessLogs)): ?>
                                            <small style="color:var(--text-muted);">Aucun téléchargement enregistré.</small>
                                        <?php else: ?>
                                            <ul style="padding-left:1.2rem;margin:.5rem 0;font-size:.8rem;">
                                                <?php foreach ($accessLogs as $access): ?>
                                                    <li title="<?= Ui::escape($access['user_agent'] ?? '') ?>">
                                                        <?= Ui::formatDate($access['accessed_at'], 'd/m/Y H:i:s') ?>
                                                        · <?= ($access['access_type'] ?? 'download') === 'preview' ? 'Aperçu' : 'Téléchargement' ?>
                                                        · <?= Ui::escape($access['ip_address']) ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                    </details>
                                </td>
                                <td class="share-actions">
                                    <?php if (!$fileDeleted): ?>
                                    <form method="POST" action="/php/actions.php">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="update_share_expiry">
                                        <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                        <select name="expiry_hours" class="form-control-modern" aria-label="Nouvelle durée">
                                            <?php foreach ($durations as $hours => $label): ?>
                                                <option value="<?= $hours ?>"><?= Ui::escape($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="btn-modern btn-outline-modern btn-sm" type="submit" title="Appliquer la durée">Prolonger</button>
                                    </form>
                                    <?php endif; ?>
                                    <form method="POST" action="/php/actions.php" onsubmit="return confirm('Révoquer ce lien de partage ?');">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="delete_share">
                                        <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                        <button class="btn-modern btn-ghost btn-sm" type="submit" title="Révoquer le lien"><i class="bi bi-trash3" style="color:var(--danger);"></i> Révoquer</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <section class="card-modern mt-4">
        <div class="card-header-modern"><i class="bi bi-folder-symlink"></i> Dossiers partagés</div>
        <div class="card-body-modern p-0">
            <?php if (empty($folderShares)): ?>
                <div class="empty-state">
                    <i class="bi bi-folder2-open" style="font-size:2.5rem;color:var(--text-muted);display:block;margin-bottom:1rem;"></i>
                    <h3>Aucun dossier partagé</h3>
                    <p>Partagez un dossier depuis la page Fichiers pour donner un accès nominatif en lecture ou en écriture.</p>
                    <a href="/php/download.php" class="btn-modern btn-outline-modern"><i class="bi bi-folder2-open"></i> Mes fichiers</a>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table-modern">
                        <thead><tr><th>Dossier</th><th>Partagé avec / par</th><th>Droits</th><th>Depuis</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($folderShares as $folderShare): ?>
                            <?php $isOwner = (int)$folderShare['owner_id'] === $userId; ?>
                            <tr>
                                <td data-label="Dossier">
                                    <a href="/php/download.php?folder=<?= (int)$folderShare['folder_id'] ?>"><?= Ui::escape($folderShare['folder_name']) ?></a>
                                </td>
                                <td data-label="Partagé avec / par">
                                    <?= $isOwner ? 'Avec ' . Ui::escape($folderShare['recipient_name']) : 'Par ' . Ui::escape($folderShare['owner_name']) ?>
                                </td>
                                <td data-label="Droits">
                                    <span class="badge-modern <?= $folderShare['permission'] === 'write' ? 'badge-success' : 'badge-primary' ?>">
                                        <?= $folderShare['permission'] === 'write' ? 'Lecture et écriture' : 'Lecture seule' ?>
                                    </span>
                                </td>
                                <td data-label="Depuis"><?= Ui::formatDate($folderShare['created_at'], 'd/m/Y H:i') ?></td>
                                <td data-label="Actions">
                                    <?php if ($isOwner): ?>
                                        <form method="POST" action="/php/actions.php" class="d-flex flex-wrap gap-2 mb-2">
                                            <?= Auth::csrfField() ?>
                                            <input type="hidden" name="action" value="update_folder_share">
                                            <input type="hidden" name="share_id" value="<?= (int)$folderShare['id'] ?>">
                                            <select name="permission" class="form-control-modern" aria-label="Droits accordés">
                                                <option value="read" <?= $folderShare['permission'] === 'read' ? 'selected' : '' ?>>Lecture seule</option>
                                                <option value="write" <?= $folderShare['permission'] === 'write' ? 'selected' : '' ?>>Lecture et écriture</option>
                                            </select>
                                            <button type="submit" class="btn-modern btn-outline-modern btn-sm">Modifier</button>
                                        </form>
                                        <form method="POST" action="/php/actions.php" onsubmit="return confirm('Révoquer l’accès de ce compte au dossier ?');">
                                            <?= Auth::csrfField() ?>
                                            <input type="hidden" name="action" value="delete_folder_share">
                                            <input type="hidden" name="share_id" value="<?= (int)$folderShare['id'] ?>">
                                            <button type="submit" class="btn-modern btn-ghost btn-sm text-danger"><i class="bi bi-person-x"></i> Révoquer</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="POST" action="/php/actions.php" onsubmit="return confirm('Retirer ce dossier de vos partages ?');">
                                            <?= Auth::csrfField() ?>
                                            <input type="hidden" name="action" value="leave_folder_share">
                                            <input type="hidden" name="share_id" value="<?= (int)$folderShare['id'] ?>">
                                            <button type="submit" class="btn-modern btn-ghost btn-sm"><i class="bi bi-box-arrow-right"></i> Quitter</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script>
function copyShareLink(button) {
    const url = window.location.origin + '/php/share.php?token=' + encodeURIComponent(button.dataset.token);
    navigator.clipboard.writeText(url).then(() => {
        button.innerHTML = '<i class="bi bi-check-lg"></i>';
        setTimeout(() => button.innerHTML = '<i class="bi bi-clipboard"></i>', 1500);
    }).catch(() => window.prompt('Copiez ce lien :', url));
}
function updateShareCountdowns() {
    document.querySelectorAll('.share-countdown').forEach((element) => {
        const seconds = Number(element.dataset.expires);
        let remaining = seconds - Math.floor(Date.now() / 1000);
        if (!Number.isFinite(remaining) || remaining <= 0) {
            element.textContent = 'Expiré';
            return;
        }
        const days = Math.floor(remaining / 86400);
        remaining %= 86400;
        const hours = Math.floor(remaining / 3600);
        remaining %= 3600;
        const minutes = Math.floor(remaining / 60);
        const secs = remaining % 60;
        element.textContent = (days ? days + ' j ' : '') + hours + ' h ' + minutes + ' min ' + secs + ' s';
    });
}
updateShareCountdowns();
setInterval(updateShareCountdowns, 1000);
</script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>

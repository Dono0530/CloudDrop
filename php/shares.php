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
$activeShareCount = 0;
foreach ($shares as $share) {
    $fileDeleted = !empty($share['file_deleted_at']) || empty($share['original_name']);
    $expiresAt = Ui::timestamp($share['expires_at']) ?? 0;
    if (!$fileDeleted && $expiresAt > time()) $activeShareCount++;
}
$inactiveShareCount = count($shares) - $activeShareCount;
$durations = [1 => '1 heure', 24 => '24 heures', 168 => '7 jours', 720 => '30 jours'];
$customExpiryMin = date('Y-m-d\\TH:i', time() + 360);
$customExpiryMax = date('Y-m-d\\TH:i', time() + (SHARE_MAX_DURATION_HOURS * 3600));
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <title>Mes liens de partage - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<main class="container-fluid px-3 px-lg-4 py-4 shares-page">
    <?= $flashMarkup ?>

    <header class="shares-hero fade-in">
        <div class="shares-hero-copy">
            <span class="shares-eyebrow"><i class="bi bi-shield-lock" aria-hidden="true"></i> Contrôle des accès</span>
            <h1>Liens et partages</h1>
            <p>Retrouvez vos liens de fichiers, ajustez leurs protections et gérez les accès aux dossiers.</p>
        </div>
        <a href="/php/download.php" class="btn-modern btn-primary-modern"><i class="bi bi-folder2-open" aria-hidden="true"></i> <span>Mes fichiers</span></a>
    </header>

    <section class="shares-overview" aria-label="Résumé des partages">
        <article class="shares-overview-card is-active">
            <span class="shares-overview-icon"><i class="bi bi-link-45deg" aria-hidden="true"></i></span>
            <div><span>Liens actifs</span><strong><?= $activeShareCount ?></strong><small>Fichiers accessibles par lien</small></div>
        </article>
        <article class="shares-overview-card">
            <span class="shares-overview-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
            <div><span>Expirés ou indisponibles</span><strong><?= $inactiveShareCount ?></strong><small>Liens à révoquer ou renouveler</small></div>
        </article>
        <article class="shares-overview-card">
            <span class="shares-overview-icon"><i class="bi bi-people" aria-hidden="true"></i></span>
            <div><span>Accès aux dossiers</span><strong><?= count($folderShares) ?></strong><small>Partages nominatifs reçus ou envoyés</small></div>
        </article>
    </section>

    <nav class="jump-links" aria-label="Accès rapides aux partages"><a href="#file-shares-title"><i class="bi bi-link-45deg"></i> Liens publics</a><a href="#folder-shares-title"><i class="bi bi-people"></i> Accès aux dossiers</a></nav>
    <section class="shares-section" aria-labelledby="file-shares-title">
        <div class="shares-section-heading">
            <div><span class="shares-section-kicker">LIENS PUBLICS</span><h2 id="file-shares-title">Liens de fichiers</h2><p>Copiez, prolongez ou révoquez l’accès à un fichier.</p></div>
            <span class="shares-section-count"><?= count($shares) ?> lien<?= count($shares) === 1 ? '' : 's' ?></span>
        </div>

    <?php if (empty($shares)): ?>
        <div class="shares-empty">
            <span class="shares-empty-icon"><i class="bi bi-link-45deg" aria-hidden="true"></i></span>
            <h3>Aucun lien de partage</h3>
            <p>Créez un lien depuis la page Fichiers à l’aide du bouton de partage.</p>
            <a href="/php/download.php" class="btn-modern btn-outline-modern"><i class="bi bi-folder2-open" aria-hidden="true"></i> Parcourir mes fichiers</a>
        </div>
    <?php else: ?>
        <section class="share-management-list" aria-label="Liens de fichiers">
            <?php foreach ($shares as $share): ?>
                <?php
                    $fileDeleted = !empty($share['file_deleted_at']) || empty($share['original_name']);
                    $expiresAt = Ui::timestamp($share['expires_at']) ?? 0;
                    $isExpired = $expiresAt <= time();
                ?>
                <article class="card-modern share-management-card <?= $fileDeleted ? 'share-management-unavailable' : '' ?>">
                    <div class="card-body-modern">
                        <header class="share-management-header">
                            <div class="share-management-file">
                                <span class="share-management-icon" aria-hidden="true"><?= FileManager::getFileIcon($share['file_extension'] ?? '') ?></span>
                                <div>
                                    <h2><?= Ui::escape($fileDeleted ? 'Fichier supprimé' : $share['original_name']) ?></h2>
                                    <p><?= $fileDeleted ? 'Ce lien ne donne plus accès à un fichier.' : FileManager::formatBytes((int)$share['file_size']) . ' · Créé le ' . Ui::formatDate($share['created_at'], 'd/m/Y H:i') ?></p>
                                </div>
                            </div>
                            <span class="badge-modern <?= $fileDeleted || $isExpired ? 'badge-danger' : 'badge-success' ?>">
                                <?= $fileDeleted ? 'Indisponible' : ($isExpired ? 'Expiré' : 'Actif') ?>
                            </span>
                        </header>

                        <div class="share-management-summary">
                            <div><span>Temps restant</span><strong class="share-countdown" data-expires="<?= $expiresAt ?>"><?= $isExpired ? 'Expiré' : 'Calcul…' ?></strong><small>Échéance : <?= Ui::formatDate($share['expires_at'], 'd/m/Y H:i') ?></small></div>
                            <div><span>Téléchargements</span><strong><?= (int)$share['download_count'] ?></strong><small><?= $share['download_limit'] === null ? 'Aucune limite' : 'Limite : ' . (int)$share['download_limit'] ?></small></div>
                            <div><span>Protection</span><strong><?= !empty($share['password_protected']) ? 'Mot de passe' : 'Aucune' ?></strong><small><?= !empty($share['password_protected']) ? 'Accès protégé' : 'Accès par lien' ?></small></div>
                        </div>

                        <div class="share-management-actions">
                            <?php if (!$fileDeleted): ?>
                                <a href="/php/share.php?token=<?= rawurlencode($share['token']) ?>" class="btn-modern btn-outline-modern btn-sm" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right"></i> Ouvrir</a>
                                <button type="button" class="btn-modern btn-primary-modern btn-sm" data-copy-share-token data-token="<?= Ui::escape($share['token']) ?>"><i class="bi bi-clipboard"></i><span>Copier le lien</span></button>
                                <form method="POST" action="/php/actions.php" class="share-expiry-form">
                                    <?= Auth::csrfField() ?>
                                    <input type="hidden" name="action" value="update_share_expiry">
                                    <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                    <div class="share-expiry-picker" data-share-expiry-picker>
                                        <div class="share-expiry-mode" aria-label="Type de nouvelle expiration">
                                            <button type="button" data-expiry-mode="preset"><i class="bi bi-lightning-charge"></i> Rapide</button>
                                            <button type="button" data-expiry-mode="custom"><i class="bi bi-calendar-event"></i> Date précise</button>
                                        </div>
                                        <div data-expiry-panel="preset">
                                            <label class="visually-hidden" for="shareDuration<?= (int)$share['id'] ?>">Nouvelle durée</label>
                                            <select id="shareDuration<?= (int)$share['id'] ?>" name="expiry_hours" class="form-control-modern">
                                                <?php foreach ($durations as $hours => $label): ?><option value="<?= $hours ?>"><?= Ui::escape($label) ?></option><?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div data-expiry-panel="custom" hidden>
                                            <label class="visually-hidden" for="shareCustomExpiry<?= (int)$share['id'] ?>">Date et heure de fin personnalisées</label>
                                            <div class="share-expiry-date-field"><i class="bi bi-calendar2-week" aria-hidden="true"></i><input id="shareCustomExpiry<?= (int)$share['id'] ?>" type="datetime-local" name="custom_expiry_at" class="form-control-modern" min="<?= $customExpiryMin ?>" max="<?= $customExpiryMax ?>" disabled></div>
                                        </div>
                                    </div>
                                    <button class="btn-modern btn-outline-modern btn-sm" type="submit">Modifier durée</button>
                                </form>
                            <?php endif; ?>
                            <form method="POST" action="/php/actions.php" data-confirm="Révoquer ce lien de partage ?" data-confirm-title="Révoquer le lien" data-confirm-tone="danger" data-confirm-button="Révoquer">
                                <?= Auth::csrfField() ?>
                                <input type="hidden" name="action" value="delete_share">
                                <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                <button class="btn-modern btn-ghost btn-sm text-danger" type="submit"><i class="bi bi-trash3"></i> Révoquer</button>
                            </form>
                        </div>

                        <details class="share-management-details">
                            <summary><i class="bi bi-sliders2" aria-hidden="true"></i> Réglages et historique</summary>
                            <div class="share-management-details-body">
                                <?php if (!$fileDeleted): ?>
                                    <form method="POST" action="/php/actions.php" class="share-settings-form">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="update_share_settings">
                                        <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                        <div>
                                            <label for="shareLimit<?= (int)$share['id'] ?>">Limite de téléchargements</label>
                                            <select id="shareLimit<?= (int)$share['id'] ?>" name="download_limit" class="form-control-modern">
                                                <option value="" <?= $share['download_limit'] === null ? 'selected' : '' ?>>Illimité</option>
                                                <?php foreach ([1, 5, 10, 25, 50, 100] as $limit): ?><option value="<?= $limit ?>" <?= (int)$share['download_limit'] === $limit ? 'selected' : '' ?>><?= $limit ?></option><?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div>
                                            <label for="sharePassword<?= (int)$share['id'] ?>">Mot de passe</label>
                                            <input id="sharePassword<?= (int)$share['id'] ?>" type="password" name="share_password" class="form-control-modern" minlength="8" maxlength="128" autocomplete="new-password" placeholder="Nouveau mot de passe">
                                        </div>
                                        <?php if (!empty($share['password_protected'])): ?><label class="share-remove-password"><input type="checkbox" name="remove_password" value="1"> Retirer le mot de passe actuel</label><?php endif; ?>
                                        <button type="submit" class="btn-modern btn-outline-modern btn-sm">Enregistrer</button>
                                    </form>
                                <?php endif; ?>
                                <div class="share-history">
                                    <h3><i class="bi bi-clock-history" aria-hidden="true"></i> Derniers accès</h3>
                                    <?php $accessLogs = $fm->getShareAccessLogs((int)$share['id'], $userId); ?>
                                    <?php if (empty($accessLogs)): ?><p>Aucun accès enregistré.</p>
                                    <?php else: ?><ul><?php foreach ($accessLogs as $access): ?><li title="<?= Ui::escape($access['user_agent'] ?? '') ?>"><strong><?= ($access['access_type'] ?? 'download') === 'preview' ? 'Aperçu' : 'Téléchargement' ?></strong><span><?= Ui::formatDate($access['accessed_at'], 'd/m/Y H:i:s') ?> · <?= Ui::escape(clouddrop_display_ip((string)$access['ip_address'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
                                </div>
                            </div>
                        </details>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    </section>

    <section class="shares-section shares-folder-section" aria-labelledby="folder-shares-title">
        <div class="shares-section-heading">
            <div><span class="shares-section-kicker">ACCÈS NOMINATIFS</span><h2 id="folder-shares-title">Dossiers partagés</h2><p>Les personnes listées ici ont un accès direct à un dossier CloudDrop.</p></div>
            <span class="shares-section-count"><?= count($folderShares) ?> accès</span>
        </div>
        <?php if (empty($folderShares)): ?>
            <div class="shares-empty shares-empty-compact">
                <span class="shares-empty-icon"><i class="bi bi-folder2-open" aria-hidden="true"></i></span>
                <h3>Aucun dossier partagé</h3>
                <p>Partagez un dossier depuis la page Fichiers pour accorder un accès en lecture ou en écriture.</p>
                <a href="/php/download.php" class="btn-modern btn-outline-modern"><i class="bi bi-folder2-open" aria-hidden="true"></i> Parcourir mes fichiers</a>
            </div>
        <?php else: ?>
            <div class="shares-folder-list">
                <?php foreach ($folderShares as $folderShare): ?>
                    <?php $isOwner = (int)$folderShare['owner_id'] === $userId; ?>
                    <article class="shares-folder-card">
                        <div class="shares-folder-identity">
                            <span class="shares-folder-icon"><i class="bi bi-folder-fill" aria-hidden="true"></i></span>
                            <div><a href="/php/download.php?folder=<?= (int)$folderShare['folder_id'] ?>"><?= Ui::escape($folderShare['folder_name']) ?></a><small>Partagé <?= $isOwner ? 'avec' : 'par' ?> <?= Ui::escape($isOwner ? $folderShare['recipient_name'] : $folderShare['owner_name']) ?></small></div>
                        </div>
                        <div class="shares-folder-permission">
                            <span class="badge-modern <?= $folderShare['permission'] === 'write' ? 'badge-success' : 'badge-primary' ?>">
                                <i class="bi <?= $folderShare['permission'] === 'write' ? 'bi-pencil-square' : 'bi-eye' ?>" aria-hidden="true"></i>
                                <?= $folderShare['permission'] === 'write' ? 'Lecture et écriture' : 'Lecture seule' ?>
                            </span>
                            <small>Depuis le <?= Ui::formatDate($folderShare['created_at'], 'd/m/Y') ?></small>
                        </div>
                        <div class="shares-folder-actions">
                            <?php if ($isOwner): ?>
                                <form method="POST" action="/php/actions.php" class="shares-folder-permission-form">
                                    <?= Auth::csrfField() ?>
                                    <input type="hidden" name="action" value="update_folder_share">
                                    <input type="hidden" name="share_id" value="<?= (int)$folderShare['id'] ?>">
                                    <label class="visually-hidden" for="folderPermission<?= (int)$folderShare['id'] ?>">Droits accordés</label>
                                    <select id="folderPermission<?= (int)$folderShare['id'] ?>" name="permission" class="form-control-modern" aria-label="Droits accordés">
                                        <option value="read" <?= $folderShare['permission'] === 'read' ? 'selected' : '' ?>>Lecture seule</option>
                                        <option value="write" <?= $folderShare['permission'] === 'write' ? 'selected' : '' ?>>Lecture et écriture</option>
                                    </select>
                                    <button type="submit" class="btn-modern btn-outline-modern btn-sm"><i class="bi bi-check2" aria-hidden="true"></i> Modifier</button>
                                </form>
                                <form method="POST" action="/php/actions.php" data-confirm="Révoquer l’accès de ce compte au dossier ?" data-confirm-title="Révoquer l’accès" data-confirm-tone="danger" data-confirm-button="Révoquer">
                                    <?= Auth::csrfField() ?>
                                    <input type="hidden" name="action" value="delete_folder_share">
                                    <input type="hidden" name="share_id" value="<?= (int)$folderShare['id'] ?>">
                                    <button type="submit" class="btn-modern btn-ghost btn-sm text-danger"><i class="bi bi-person-x" aria-hidden="true"></i> Révoquer</button>
                                </form>
                            <?php else: ?>
                                <form method="POST" action="/php/actions.php" data-confirm="Retirer ce dossier de vos partages ?" data-confirm-title="Quitter le partage" data-confirm-tone="danger" data-confirm-button="Quitter">
                                    <?= Auth::csrfField() ?>
                                    <input type="hidden" name="action" value="leave_folder_share">
                                    <input type="hidden" name="share_id" value="<?= (int)$folderShare['id'] ?>">
                                    <button type="submit" class="btn-modern btn-outline-modern btn-sm"><i class="bi bi-box-arrow-right" aria-hidden="true"></i> Quitter le partage</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/share-expiry.js') ?>" defer></script>
<script<?= Ui::cspNonceAttribute() ?>>
function copyShareLink(button) {
    const url = window.location.origin + '/php/share.php?token=' + encodeURIComponent(button.dataset.token);
    const original = button.innerHTML;
    navigator.clipboard.writeText(url).then(() => {
        button.innerHTML = '<i class="bi bi-check-lg"></i><span>Copié</span>';
        setTimeout(() => button.innerHTML = original, 1500);
    }).catch(() => { void window.CloudDropDialogs?.showCopy(url); });
}
document.querySelectorAll('[data-copy-share-token]').forEach(button => {
    button.addEventListener('click', () => copyShareLink(button));
});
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

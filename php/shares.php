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
$showFolders = ($_GET['view'] ?? '') === 'folders';
$hasRows = !empty($showFolders ? $folderShares : $shares);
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
    <title>Partages - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<main class="container-fluid px-3 px-lg-4 py-4 shares-page share-hub">
    <?= $flashMarkup ?>


    <header class="shares-hero">
        <h1>Partages</h1>
        <a href="/php/download.php" class="btn-modern btn-primary-modern"><i class="bi bi-folder2-open"></i> Mes fichiers</a>
    </header>
    <nav class="hub-tabs" aria-label="Types de partage">
        <a href="?view=links" <?= !$showFolders ? 'aria-current="page"' : '' ?>><i class="bi bi-link-45deg"></i> Liens <span><?= count($shares) ?></span></a>
        <a href="?view=folders" <?= $showFolders ? 'aria-current="page"' : '' ?>><i class="bi bi-folder2"></i> Dossiers <span><?= count($folderShares) ?></span></a>
    </nav>
    <?php if ($hasRows): ?>
        <div class="hub-tools" hidden>
            <label><i class="bi bi-search" aria-hidden="true"></i>
                <input type="search" id="shareQuery" aria-label="Rechercher un partage" placeholder="<?= $showFolders ? 'Dossier ou personne…' : 'Rechercher un fichier…' ?>">
            </label>
            <select id="shareFilter" class="form-control-modern" aria-label="Filtrer les partages">
                <?php if ($showFolders): ?>
                    <option value="">Tous les accès</option><option value="sent">Accès accordés</option><option value="received">Accès reçus</option>
                <?php else: ?>
                    <option value="">Tous les liens</option><option value="active">Actifs</option><option value="expired">Expirés</option><option value="limited">Limite atteinte</option><option value="deleted">Indisponibles</option>
                <?php endif; ?>
            </select>
        </div>
        <div class="hub-results" role="status" hidden></div>
        <button type="button" class="btn-modern btn-outline-modern" id="clearShares" hidden>Effacer les filtres</button>
    <?php endif; ?>

    <?php if (!$showFolders): ?>
    <section aria-label="Liens de fichiers">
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
                    $limited = $share['download_limit'] !== null && (int)$share['download_count'] >= (int)$share['download_limit'];
                    $status = $fileDeleted ? 'deleted' : ($isExpired ? 'expired' : ($limited ? 'limited' : 'active'));
                    $labels = ['active' => 'Actif', 'limited' => 'Limite atteinte', 'expired' => 'Expiré', 'deleted' => 'Indisponible'];
                ?>
                <article class="hub-link" data-share-row data-status="<?= $status ?>" data-end="<?= $expiresAt ?>">
                    <div class="hub-line">
                        <span class="share-management-icon" aria-hidden="true"><?= FileManager::getFileIcon($share['file_extension'] ?? '') ?></span>
                        <div class="hub-name">
                            <h2 data-search-name><?= Ui::escape($fileDeleted ? 'Fichier supprimé' : $share['original_name']) ?></h2>
                            <div class="hub-meta">
                                <span class="hub-state"><?= $labels[$status] ?></span>
                                <?php if (!$fileDeleted): ?>
                                    <span><?= $isExpired ? 'Expiré le' : 'Expire le' ?> <?= Ui::formatDate($share['expires_at'], 'd/m/Y à H:i') ?></span>
                                    <?php if ($share['password_protected']): ?><span><i class="bi bi-lock"></i> Protégé</span><?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <span class="hub-count"><i class="bi bi-download"></i> <?= (int)$share['download_count'] ?><?= $share['download_limit'] !== null ? ' / ' . (int)$share['download_limit'] : '' ?> <span class="visually-hidden">téléchargements</span></span>
                        <?php if ($status === 'active'): ?>
                            <button type="button" class="btn-modern btn-primary-modern btn-sm" data-copy-share-token data-token="<?= Ui::escape($share['token']) ?>"><i class="bi bi-clipboard"></i><span aria-live="polite">Copier le lien</span></button>
                        <?php endif; ?>
                    </div>
                    <details class="hub-options" name="link-options">
                        <summary><i class="bi bi-sliders2"></i> Gérer<span class="visually-hidden"> — Réglages et historique</span><i class="bi bi-chevron-down"></i></summary>
                        <div class="hub-panel">
                            <?php if (!$fileDeleted): ?>
                                <div class="hub-origin">
                                    <span><?= FileManager::formatBytes((int)$share['file_size']) ?> · Créé le <?= Ui::formatDate($share['created_at'], 'd/m/Y H:i') ?></span>
                                    <a target="_blank" rel="noopener noreferrer" href="/php/share.php?token=<?= rawurlencode($share['token']) ?>">Ouvrir le lien <i class="bi bi-box-arrow-up-right"></i></a>
                                </div>
                                <h3>Échéance <small class="text-muted" data-remaining></small></h3>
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
                                    <button class="btn-modern btn-outline-modern btn-sm" type="submit">Appliquer la durée</button>
                                </form>
                                <h3>Protection et téléchargements</h3>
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
                            <form method="POST" action="/php/actions.php" data-confirm="Révoquer ce lien de partage ?" data-confirm-title="Révoquer le lien" data-confirm-tone="danger" data-confirm-button="Révoquer">
                                <?= Auth::csrfField() ?>
                                <input type="hidden" name="action" value="delete_share">
                                <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                <button class="btn-modern btn-ghost btn-sm text-danger" type="submit"><i class="bi bi-trash3"></i> Révoquer</button>
                            </form>
                        </div>
                    </details>
                </article>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
    </section>
    <?php else: ?>
    <section aria-label="Dossiers partagés">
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
                    <article class="shares-folder-card" data-share-row data-status="<?= $isOwner ? 'sent' : 'received' ?>">
                        <div class="shares-folder-identity" data-search-name>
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
    <?php endif; ?>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/share-expiry.js') ?>" defer></script>
<script<?= Ui::cspNonceAttribute() ?> src="<?= Ui::asset('/js/shares.js') ?>" defer></script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>

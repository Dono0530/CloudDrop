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
                                    <span><?= FileManager::formatBytes((int)$share['file_size']) ?> · Créé le <?= Ui::formatDate($share['created_at'], 'd/m/Y à H:i') ?></span>
                                    <a class="btn-modern btn-outline-modern" target="_blank" rel="noopener noreferrer" href="/php/share.php?token=<?= rawurlencode($share['token']) ?>">
                                        <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Ouvrir le lien
                                    </a>
                                </div>
                                <div class="manage-grid">
                                    <form method="POST" action="/php/actions.php" class="manage-block">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="update_share_expiry">
                                        <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                        <h3><i class="bi bi-calendar3"></i> Expiration</h3>
                                        <p class="manage-note"><?= $isExpired ? 'Ce lien a expiré.' : 'Échéance ' ?><span data-remaining <?= $isExpired ? 'hidden' : '' ?>></span></p>
                                        <div data-share-expiry-picker>
                                            <div class="share-expiry-mode" role="group" aria-label="Type de nouvelle expiration">
                                                <button type="button" data-expiry-mode="preset" aria-pressed="true">Durée</button>
                                                <button type="button" data-expiry-mode="custom" aria-pressed="false">Date précise</button>
                                            </div>
                                            <fieldset data-expiry-panel="preset">
                                                <legend>À partir de maintenant</legend>
                                                <div class="manage-choices">
                                                    <?php foreach ($durations as $hours => $label): ?>
                                                        <label><input type="radio" name="expiry_hours" value="<?= $hours ?>" required><span><?= Ui::escape($label) ?></span></label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </fieldset>
                                            <div data-expiry-panel="custom" hidden>
                                                <label for="shareCustomExpiry<?= (int)$share['id'] ?>">Date et heure de fin</label>
                                                <input id="shareCustomExpiry<?= (int)$share['id'] ?>" type="datetime-local" name="custom_expiry_at" class="form-control-modern" min="<?= $customExpiryMin ?>" max="<?= $customExpiryMax ?>" required disabled>
                                            </div>
                                        </div>
                                        <button class="btn-modern btn-primary-modern" type="submit"><?= $isExpired ? 'Renouveler le lien' : 'Modifier l’échéance' ?></button>
                                    </form>
                                    <form method="POST" action="/php/actions.php" class="manage-block">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="update_share_settings">
                                        <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                        <h3><i class="bi bi-shield-lock"></i> Conditions d’accès</h3>
                                        <fieldset>
                                            <legend>Limite de téléchargements</legend>
                                            <div class="manage-choices limits">
                                                <label><input type="radio" name="download_limit" value="" <?= $share['download_limit'] === null ? 'checked' : '' ?>><span>Illimité</span></label>
                                                <?php foreach (SHARE_DOWNLOAD_LIMITS as $limit): ?>
                                                    <label><input type="radio" name="download_limit" value="<?= (int)$limit ?>" <?= (int)$share['download_limit'] === (int)$limit ? 'checked' : '' ?>><span><?= (int)$limit ?></span></label>
                                                <?php endforeach; ?>
                                            </div>
                                        </fieldset>
                                        <div>
                                            <label for="sharePassword<?= (int)$share['id'] ?>">Mot de passe</label>
                                            <input id="sharePassword<?= (int)$share['id'] ?>" type="password" name="share_password" class="form-control-modern" minlength="8" maxlength="128" autocomplete="new-password" placeholder="<?= $share['password_protected'] ? 'Laisser vide pour le conserver' : 'Facultatif · 8 caractères minimum' ?>">
                                            <?php if ($share['password_protected']): ?>
                                                <label class="manage-remove"><input type="checkbox" name="remove_password" value="1"> Retirer le mot de passe actuel</label>
                                            <?php endif; ?>
                                        </div>
                                        <button type="submit" class="btn-modern btn-primary-modern">Enregistrer les accès</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                            <details class="manage-history">
                                <summary><i class="bi bi-clock-history"></i> Derniers accès <i class="bi bi-chevron-down"></i></summary>
                                <div class="share-history">
                                    <?php $accessLogs = $fm->getShareAccessLogs((int)$share['id'], $userId); ?>
                                    <?php if (empty($accessLogs)): ?><p>Aucun accès enregistré.</p>
                                    <?php else: ?><ul><?php foreach ($accessLogs as $access): ?><li title="<?= Ui::escape($access['user_agent'] ?? '') ?>"><strong><?= ($access['access_type'] ?? 'download') === 'preview' ? 'Aperçu' : 'Téléchargement' ?></strong><span><?= Ui::formatDate($access['accessed_at'], 'd/m/Y H:i:s') ?> · <?= Ui::escape(clouddrop_display_ip((string)$access['ip_address'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
                                </div>
                            </details>
                            <form method="POST" action="/php/actions.php" data-confirm="Révoquer ce lien de partage ?" data-confirm-title="Révoquer le lien" data-confirm-tone="danger" data-confirm-button="Révoquer">
                                <?= Auth::csrfField() ?>
                                <input type="hidden" name="action" value="delete_share">
                                <input type="hidden" name="share_id" value="<?= (int)$share['id'] ?>">
                                <button class="btn-modern manage-revoke" type="submit"><i class="bi bi-trash3"></i> Révoquer le lien</button>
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

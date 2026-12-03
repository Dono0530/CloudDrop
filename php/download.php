<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireLogin();

require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/Avatar.php';

$fm = new FileManager();

$search = trim($_GET['q'] ?? '');
$sort = $_GET['sort'] ?? 'date_desc';
$ext = trim($_GET['ext'] ?? '');
$folderId = (int)($_GET['folder'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;

$filters = [
    'search' => $search, 'sort' => $sort,
    'limit' => $perPage, 'offset' => $offset,
    'folder_id' => $folderId,
];
$filters['visible_to_user_id'] = (int)$_SESSION['user_id'];
if ($ext) $filters['extension'] = $ext;

$userId = (int)$_SESSION['user_id'];
$folders = $fm->getFoldersVisibleToUser($userId);
$currentFolder = $folderId ? $fm->getFolderById($folderId) : null;
if ($currentFolder && !$fm->canAccessFolder($currentFolder, $userId)) {
    render_error_page(404);
}
$foldersHere = $fm->getChildFolders($folderId, $userId);
$parentFolder = $currentFolder && (int)($currentFolder['parent_id'] ?? 0) > 0
    ? $fm->getFolderById((int)$currentFolder['parent_id']) : null;
$canOpenParent = $parentFolder && $fm->canAccessFolder($parentFolder, $userId);
$files = $fm->getFiles($filters);
$totalFiles = $fm->countFiles($filters);
$totalPages = max(1, ceil($totalFiles / $perPage));
$extensions = $fm->getAvailableExtensions((int)$_SESSION['user_id']);
$allFolders = $fm->getFoldersForUpload($userId);

$sortLabels = [
    'date_desc' => 'Plus récent', 'date_asc' => 'Plus ancien',
    'name_asc' => 'Nom A-Z', 'name_desc' => 'Nom Z-A',
    'size_desc' => 'Plus gros', 'size_asc' => 'Plus petit',
];
$hasActiveFilters = $search !== '' || $ext !== '' || $sort !== 'date_desc';
$resetFiltersUrl = $folderId > 0 ? '?folder=' . $folderId : '/php/download.php';

?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <meta name="csrf-token" content="<?= Ui::escape($_SESSION[CSRF_TOKEN_NAME]) ?>">
    <title>Fichiers - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>

<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>

<main class="container-fluid px-4 py-4">
    <?= Ui::renderFlashMessages() ?>
    <div class="page-header fade-in">
        <h1><i class="bi bi-folder2-open"></i> <?php if ($currentFolder): ?><?= Ui::escape($currentFolder['name']) ?><?php else: ?>Tous les fichiers<?php endif; ?></h1>
        <p><?= $totalFiles ?> fichier(s) <?php if ($currentFolder): ?>dans ce dossier<?php endif; ?></p>
    </div>

    <!-- Dossiers -->
    <?php if ($currentFolder && $canOpenParent): ?>
        <a class="btn-modern btn-outline-modern btn-sm mb-3" href="?folder=<?= (int)$parentFolder['id'] ?>">
            <i class="bi bi-arrow-left"></i> Dossier parent
        </a>
    <?php elseif ($currentFolder): ?>
        <a class="btn-modern btn-outline-modern btn-sm mb-3" href="/php/download.php">
            <i class="bi bi-arrow-left"></i> Tous les fichiers
        </a>
    <?php endif; ?>

    <?php if (!empty($foldersHere)): ?>
    <div class="mb-4 fade-in fade-in-delay-1">
        <div class="d-flex align-items-center gap-2 mb-3">
            <h6 style="font-weight:600;margin:0;"><i class="bi bi-collection"></i> Sous-dossiers</h6>
        </div>
        <div class="d-flex flex-wrap gap-3">
            <?php foreach ($foldersHere as $folder): ?>
            <div class="card-modern" style="padding:1rem 1.25rem;min-width:220px;max-width:100%;">
                <div class="d-flex align-items-center gap-2">
                    <a href="?folder=<?= (int)$folder['id'] ?>" style="text-decoration:none;color:var(--text);display:flex;align-items:center;gap:0.5rem;flex:1;min-width:0;">
                        <i class="bi bi-folder-fill" style="color:var(--warning);font-size:1.5rem;"></i>
                        <div style="min-width:0;">
                            <div style="font-weight:500;font-size:0.9rem;overflow-wrap:anywhere;"><?= Ui::escape($folder['name']) ?></div>
                            <div style="font-size:0.75rem;color:var(--text-muted);">
                                <?= (int)$folder['file_count'] ?> fichier(s)
                                <?php if (!empty($folder['owner_name'])): ?> · <?= !empty($folder['can_manage_share']) ? 'Votre dossier' : 'Partagé par ' . Ui::escape($folder['owner_name']) ?><?php endif; ?>
                            </div>
                            <?php if (in_array($folder['shared_permission'] ?? '', ['read', 'write'], true)): ?>
                                <span class="badge-modern badge-primary mt-1"><?= $folder['shared_permission'] === 'write' ? 'Lecture et écriture' : 'Lecture seule' ?></span>
                            <?php endif; ?>
                        </div>
                    </a>
                    <div class="d-flex gap-1">
                        <?php if (!empty($folder['can_manage_share'])): ?>
                            <button type="button" class="btn-modern btn-outline-modern btn-sm"
                                data-bs-toggle="modal" data-bs-target="#folderShareModal"
                                data-folder-id="<?= (int)$folder['id'] ?>" data-folder-name="<?= Ui::escape($folder['name']) ?>"
                                title="Gérer le partage nominatif">
                                <i class="bi bi-person-plus"></i>
                            </button>
                        <?php endif; ?>
                        <?php if ((int)$folder['user_id'] === $userId): ?>
                            <form method="POST" action="/php/actions.php" onsubmit="return confirm('Supprimer ce dossier ? Les fichiers seront déplacés à la racine.');">
                                <?= Auth::csrfField() ?>
                                <input type="hidden" name="action" value="delete_folder">
                                <input type="hidden" name="folder_id" value="<?= (int)$folder['id'] ?>">
                                <button type="submit" class="btn-modern btn-ghost btn-sm" title="Supprimer le dossier">
                                    <i class="bi bi-trash3 text-danger"></i>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Actions -->
    <?php if ($folderId === 0 || $fm->canWriteFolder($folderId, $userId)): ?>
    <div class="d-flex justify-content-end gap-2 flex-wrap mb-4 fade-in fade-in-delay-1">
        <a href="/php/upload.php<?= $folderId > 0 ? '?folder=' . $folderId : '' ?>" class="btn-modern btn-primary-modern btn-sm">
            <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Uploader ici
        </a>
        <button class="btn-modern btn-outline-modern btn-sm" data-bs-toggle="modal" data-bs-target="#newFolderModal">
            <i class="bi bi-folder-plus"></i> Nouveau dossier
        </button>
    </div>
    <?php elseif ($currentFolder): ?>
        <p class="text-muted small mb-4"><i class="bi bi-eye"></i> Vous avez un accès en lecture seule à ce dossier.</p>
    <?php endif; ?>

    <!-- Filtres -->
    <div class="card-modern mb-4 fade-in fade-in-delay-1 file-filters-card">
        <div class="card-body-modern">
            <form method="GET" class="file-filters">
                <?php if ($folderId): ?><input type="hidden" name="folder" value="<?= $folderId ?>"><?php endif; ?>
                <div class="file-filters-heading">
                    <div>
                        <span class="file-filters-kicker"><i class="bi bi-sliders2" aria-hidden="true"></i> Organisation</span>
                        <h2>Rechercher et trier</h2>
                    </div>
                    <?php if ($hasActiveFilters): ?>
                        <a href="<?= Ui::escape($resetFiltersUrl) ?>" class="btn-modern btn-ghost btn-sm">
                            <i class="bi bi-x-circle" aria-hidden="true"></i> Réinitialiser
                        </a>
                    <?php endif; ?>
                </div>
                <div class="file-filters-grid">
                    <div class="file-filter-field file-filter-search">
                        <label for="fileSearch">Nom du fichier</label>
                        <div class="search-bar">
                            <span class="search-icon"><i class="bi bi-search" aria-hidden="true"></i></span>
                            <input id="fileSearch" type="search" name="q" class="form-control-modern" placeholder="Rechercher un fichier..."
                                   value="<?= Ui::escape($search) ?>" style="padding-left:2.5rem;">
                        </div>
                    </div>
                    <div class="file-filter-field">
                        <label for="fileSort">Trier par</label>
                        <div class="file-filter-select">
                            <i class="bi bi-sort-down" aria-hidden="true"></i>
                            <select id="fileSort" name="sort" class="form-control-modern">
                            <?php foreach ($sortLabels as $val => $label): ?>
                                <option value="<?= $val ?>" <?= $sort === $val ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="file-filter-field">
                        <label for="fileExtension">Type de fichier</label>
                        <div class="file-filter-select">
                            <i class="bi bi-file-earmark" aria-hidden="true"></i>
                            <select id="fileExtension" name="ext" class="form-control-modern">
                            <option value="">Tous les types</option>
                            <?php foreach ($extensions as $e): ?>
                                <option value="<?= Ui::escape($e['file_extension']) ?>" <?= $ext === $e['file_extension'] ? 'selected' : '' ?>>
                                    .<?= Ui::escape($e['file_extension']) ?> (<?= $e['count'] ?>)
                                </option>
                            <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="file-filter-actions">
                        <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-funnel" aria-hidden="true"></i> Appliquer</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Liste -->
    <div class="card-modern fade-in fade-in-delay-2">
        <div class="card-body-modern p-0">
            <?php if (empty($files)): ?>
                <div class="empty-state">
                    <i class="bi bi-search" style="font-size:3rem;color:var(--text-muted);display:block;margin-bottom:1rem;"></i>
                    <h3>Aucun fichier trouvé</h3>
                    <p>Essayez de modifier vos critères de recherche.</p>
                </div>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table class="table-modern">
                        <thead>
                            <tr><th>Fichier</th><th>Taille</th><th>Uploadé par</th><th>Date</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($files as $file): ?>
                            <tr class="<?= empty($file['storage_available']) ? 'file-row-unavailable' : '' ?>">
                                <td>
                                    <div class="file-name">
                                        <span class="icon"><?= FileManager::getFileIcon($file['file_extension']) ?></span>
                                        <span><?= Ui::escape($file['original_name']) ?></span>
                                        <?php if (empty($file['storage_available'])): ?>
                                            <span class="badge-modern badge-warning file-availability"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Indisponible</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td><?= FileManager::formatBytes($file['file_size']) ?></td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <?= Avatar::render($file['uploader_avatar_filename'] ?? null, (int)($file['user_id'] ?? 0), (string)($file['uploader_name'] ?? '?'), 'avatar avatar-sm') ?>
                                        <span><?= Ui::escape($file['uploader_name'] ?? 'Inconnu') ?></span>
                                    </div>
                                </td>
                                <td><?= Ui::formatDate($file['uploaded_at'], 'd/m/Y H:i') ?></td>
                                <td>
                                    <?php
                                    $canWriteFile = $fm->canWriteFile($file, $userId);
                                    $canManageFile = (int)$file['user_id'] === $userId;
                                    ?>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php if (!empty($file['storage_available']) && $fm->isPreviewable($file['file_extension'])): ?>
                                            <a href="/php/preview.php?id=<?= (int)$file['id'] ?>" class="btn-modern btn-outline-modern btn-sm" title="Aperçu"><i class="bi bi-eye"></i></a>
                                        <?php endif; ?>
                                        <?php if (!empty($file['storage_available'])): ?>
                                            <a href="/php/download_file.php?id=<?= (int)$file['id'] ?>" class="btn-modern btn-primary-modern btn-sm" title="Télécharger"><i class="bi bi-download"></i></a>
                                        <?php endif; ?>
                                        <?php if (!empty($file['storage_available']) && $canManageFile): ?>
                                            <button type="button" class="btn-modern btn-outline-modern btn-sm" title="Créer un lien de partage"
                                                onclick="shareFile(<?= (int)$file['id'] ?>, <?= htmlspecialchars(json_encode((string)$file['original_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>)">
                                                <i class="bi bi-share"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php if (!empty($file['storage_available']) && $canWriteFile): ?>
                                            <button type="button" class="btn-modern btn-outline-modern btn-sm" title="Renommer"
                                                onclick="openRenameModal(<?= (int)$file['id'] ?>, <?= htmlspecialchars(json_encode((string)$file['original_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>)">
                                                <i class="bi bi-pencil"></i>
                                            </button>
                                            <button type="button" class="btn-modern btn-outline-modern btn-sm" title="Déplacer"
                                                onclick="openMoveModal(<?= (int)$file['id'] ?>, <?= htmlspecialchars(json_encode((string)$file['original_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>)">
                                                <i class="bi bi-folder-symlink"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php if ($canWriteFile): ?>
                                            <form method="POST" action="/php/actions.php" onsubmit="return confirm('Supprimer ce fichier ?');">
                                                <?= Auth::csrfField() ?>
                                                <input type="hidden" name="action" value="delete_file">
                                                <input type="hidden" name="file_id" value="<?= (int)$file['id'] ?>">
                                                <button type="submit" class="btn-modern btn-ghost btn-sm" title="Supprimer le fichier">
                                                    <i class="bi bi-trash3 text-danger"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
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

    <?php if ($totalPages > 1): ?>
    <div class="mt-4 fade-in fade-in-delay-3">
        <div class="pagination-modern">
            <?php if ($page > 1): ?>
                <a href="?<?= Ui::escape(http_build_query(array_merge($_GET, ['page' => $page - 1]))) ?>"><i class="bi bi-chevron-left"></i></a>
            <?php endif; ?>
            <?php $start = max(1, $page - 2); $end = min($totalPages, $page + 2); for ($i = $start; $i <= $end; $i++): ?>
                <?php if ($i === $page): ?>
                    <span class="active"><?= $i ?></span>
                <?php else: ?>
                    <a href="?<?= Ui::escape(http_build_query(array_merge($_GET, ['page' => $i]))) ?>"><?= $i ?></a>
                <?php endif; ?>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <a href="?<?= Ui::escape(http_build_query(array_merge($_GET, ['page' => $page + 1]))) ?>"><i class="bi bi-chevron-right"></i></a>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</main>

<!-- Modal Nouveau Dossier -->
<div class="modal fade" id="newFolderModal" tabindex="-1">
    <div class="modal-dialog modal-modern">
        <div class="modal-content">
            <form method="POST" action="/php/actions.php">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="action" value="create_folder">
                <input type="hidden" name="parent_id" value="<?= (int)$folderId ?>">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-folder-plus"></i> Nouveau dossier</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="form-group-modern">
                        <label>Nom du dossier</label>
                        <input type="text" name="folder_name" class="form-control-modern" required placeholder="Mon dossier">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-modern btn-ghost" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-folder-plus"></i> Créer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Partage de dossier nominatif -->
<div class="modal fade" id="folderShareModal" tabindex="-1" aria-labelledby="folderShareTitle" aria-hidden="true"
     data-csrf-name="<?= Ui::escape(CSRF_TOKEN_NAME) ?>" data-csrf-token="<?= Ui::escape($_SESSION[CSRF_TOKEN_NAME]) ?>">
    <div class="modal-dialog modal-modern modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="folderShareTitle"><i class="bi bi-person-plus"></i> Partager un dossier</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <p id="folderShareName" class="fw-semibold"></p>
                <form id="folderShareForm" method="POST" action="/php/actions.php">
                    <?= Auth::csrfField() ?>
                    <input type="hidden" name="action" value="create_folder_share">
                    <input type="hidden" name="folder_id" id="folderShareId">
                    <div class="form-group-modern position-relative">
                        <label for="folderShareRecipient">Rechercher un compte par pseudo</label>
                        <input type="text" id="folderShareRecipient" class="form-control-modern" autocomplete="off" role="combobox" aria-autocomplete="list" aria-controls="folderShareSuggestions" aria-expanded="false" placeholder="Saisir au moins 2 caractères">
                        <div id="folderShareSuggestions" class="folder-share-suggestions" role="listbox" hidden></div>
                        <div id="folderShareChips" class="folder-share-chips" aria-live="polite"></div>
                        <small class="text-muted">Jusqu’à 10 comptes. La recherche porte sur les pseudos.</small>
                    </div>
                    <div class="form-group-modern">
                        <label for="folderSharePermission">Droits accordés</label>
                        <select id="folderSharePermission" name="permission" class="form-control-modern" required>
                            <option value="read">Lecture seule</option>
                            <option value="write">Lecture et écriture</option>
                        </select>
                        <small class="text-muted">Le partage couvre aussi les sous-dossiers.</small>
                    </div>
                </form>
                <hr>
                <section aria-labelledby="folderShareExistingTitle">
                    <h6 id="folderShareExistingTitle">Personnes ayant déjà accès</h6>
                    <div id="folderShareExisting" class="folder-share-existing" aria-live="polite">
                        <p class="text-muted small">Chargement des accès…</p>
                    </div>
                </section>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-modern btn-ghost" data-bs-dismiss="modal">Fermer</button>
                <button type="submit" form="folderShareForm" class="btn-modern btn-primary-modern"><i class="bi bi-share"></i> Enregistrer le partage</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Renommer fichier -->
<div class="modal fade" id="renameModal" tabindex="-1" aria-labelledby="renameModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-modern">
        <div class="modal-content">
            <form method="POST" action="/php/actions.php">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="action" value="rename_file">
                <input type="hidden" name="file_id" id="renameFileId">
                <div class="modal-header">
                    <h5 class="modal-title" id="renameModalTitle"><i class="bi bi-pencil"></i> Renommer le fichier</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <p id="renameFileName" class="text-muted"></p>
                    <label class="form-label" for="renameNewName">Nouveau nom</label>
                    <input type="text" id="renameNewName" name="new_name" class="form-control-modern" maxlength="255" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-modern btn-ghost" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn-modern btn-primary-modern">Enregistrer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Déplacer Fichier -->
<div class="modal fade" id="moveModal" tabindex="-1">
    <div class="modal-dialog modal-modern">
        <div class="modal-content">
            <form method="POST" action="/php/actions.php">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="action" value="move_file">
                <input type="hidden" name="file_id" id="moveFileId">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-folder-symlink"></i> Déplacer le fichier</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p id="moveFileName" style="font-weight:500;margin-bottom:1rem;"></p>
                    <div class="form-group-modern">
                        <label>Déplacer vers</label>
                        <select name="target_folder" class="form-control-modern" id="moveTargetFolder">
                            <option value="0">Racine (aucun dossier)</option>
                            <?php foreach ($allFolders as $f): ?>
                                <option value="<?= $f['id'] ?>">
                                    <?= Ui::escape($f['name']) ?>
                                    <?php if ((int)($f['user_id'] ?? 0) !== $userId && isset($f['owner_name'])): ?>
                                        — <?= Ui::escape($f['owner_name']) ?>
                                    <?php endif; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-modern btn-ghost" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-folder-symlink"></i> Déplacer</button>
                </div>
            </form>
        </div>
    </div>
</div>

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
                <div class="form-group-modern">
                    <label for="sharePassword">Mot de passe (facultatif, 8 caractères minimum)</label>
                    <input type="password" id="sharePassword" class="form-control-modern" minlength="8" maxlength="128" autocomplete="new-password">
                </div>
                <div class="form-group-modern">
                    <label for="shareDownloadLimit">Nombre maximal de téléchargements</label>
                    <select id="shareDownloadLimit" class="form-control-modern">
                        <option value="">Illimité</option>
                        <option value="1">1 téléchargement</option>
                        <option value="5">5 téléchargements</option>
                        <option value="10">10 téléchargements</option>
                        <option value="25">25 téléchargements</option>
                        <option value="50">50 téléchargements</option>
                        <option value="100">100 téléchargements</option>
                    </select>
                </div>
                <div id="shareResult" style="display:none;">
                    <label style="font-size:0.85rem;font-weight:500;margin-bottom:0.3rem;display:block;">Lien de partage</label>
                    <div class="share-result-row">
                        <input type="text" id="shareLink" class="form-control-modern" readonly aria-label="Lien de partage créé">
                        <button type="button" class="btn-modern btn-primary-modern share-result-copy" onclick="copyShareLink()" title="Copier le lien">
                            <i class="bi bi-clipboard" aria-hidden="true"></i><span>Copier</span>
                        </button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-modern btn-ghost" data-bs-dismiss="modal">Fermer</button>
                <button type="button" class="btn-modern btn-primary-modern" id="shareBtn" onclick="createShare()"><i class="bi bi-link-45deg"></i> Générer le lien</button>
            </div>
        </div>
    </div>
</div>

<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/share-expiry.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/file-filters.js') ?>" defer></script>
<script>
const folderShareModal = document.getElementById('folderShareModal');
const folderShareRecipient = document.getElementById('folderShareRecipient');
const folderShareSuggestions = document.getElementById('folderShareSuggestions');
const folderShareChips = document.getElementById('folderShareChips');
const folderShareExisting = document.getElementById('folderShareExisting');
const selectedFolderRecipients = new Map();
let folderLookupTimer = 0;
let folderLookupController = null;
let folderSuggestionIndex = -1;

function folderShareCsrfField() {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = folderShareModal.dataset.csrfName;
    input.value = folderShareModal.dataset.csrfToken;
    return input;
}
function renderFolderShareChips() {
    folderShareChips.replaceChildren();
    const form = document.getElementById('folderShareForm');
    form.querySelectorAll('input[name="recipient_pseudos[]"]').forEach(input => input.remove());
    for (const [pseudo] of selectedFolderRecipients) {
        const chip = document.createElement('span');
        chip.className = 'folder-share-chip';
        const label = document.createElement('span');
        label.textContent = pseudo;
        const remove = document.createElement('button');
        remove.type = 'button'; remove.className = 'folder-share-chip-remove'; remove.setAttribute('aria-label', 'Retirer ' + pseudo); remove.textContent = '×';
        remove.addEventListener('click', () => { selectedFolderRecipients.delete(pseudo); renderFolderShareChips(); folderShareRecipient.focus(); });
        chip.append(label, remove); folderShareChips.append(chip);
        const hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = 'recipient_pseudos[]'; hidden.value = pseudo; form.append(hidden);
    }
}
function addFolderRecipient(user) {
    if (selectedFolderRecipients.size >= 10 || !user?.pseudo) return;
    selectedFolderRecipients.set(user.pseudo, Number(user.id) || 0);
    folderShareRecipient.value = '';
    folderShareSuggestions.hidden = true;
    folderShareRecipient.setAttribute('aria-expanded', 'false');
    folderShareRecipient.removeAttribute('aria-activedescendant');
    renderFolderShareChips();
    folderShareRecipient.focus();
}
function appendShareField(form, name, value) {
    const input = document.createElement('input'); input.type = 'hidden'; input.name = name; input.value = String(value); form.append(input);
}
function renderExistingFolderShares(shares) {
    folderShareExisting.replaceChildren();
    if (!shares.length) { const empty = document.createElement('p'); empty.className = 'text-muted small'; empty.textContent = 'Aucun autre compte n’a accès à ce dossier.'; folderShareExisting.append(empty); return; }
    for (const share of shares) {
        const row = document.createElement('div'); row.className = 'folder-share-row';
        const name = document.createElement('strong'); name.textContent = share.recipient_name;
        const permissions = document.createElement('form'); permissions.method = 'POST'; permissions.action = '/php/actions.php'; permissions.className = 'folder-share-permission-form';
        permissions.append(folderShareCsrfField()); appendShareField(permissions, 'action', 'update_folder_share'); appendShareField(permissions, 'share_id', share.id);
        const select = document.createElement('select'); select.name = 'permission'; select.className = 'form-control-modern'; select.setAttribute('aria-label', 'Droits pour ' + share.recipient_name);
        for (const [value, label] of [['read', 'Lecture seule'], ['write', 'Lecture et écriture']]) { const option = new Option(label, value); option.selected = share.permission === value; select.add(option); }
        const save = document.createElement('button'); save.type = 'submit'; save.className = 'btn-modern btn-outline-modern btn-sm'; save.textContent = 'Enregistrer'; permissions.append(select, save);
        const removeForm = document.createElement('form'); removeForm.method = 'POST'; removeForm.action = '/php/actions.php';
        removeForm.addEventListener('submit', event => { if (!confirm('Révoquer l’accès de ' + share.recipient_name + ' ?')) event.preventDefault(); });
        removeForm.append(folderShareCsrfField()); appendShareField(removeForm, 'action', 'delete_folder_share'); appendShareField(removeForm, 'share_id', share.id);
        const remove = document.createElement('button'); remove.type = 'submit'; remove.className = 'btn-modern btn-ghost btn-sm'; remove.setAttribute('aria-label', 'Révoquer l’accès de ' + share.recipient_name); remove.innerHTML = '<i class="bi bi-trash3 text-danger" aria-hidden="true"></i>'; removeForm.append(remove);
        row.append(name, permissions, removeForm); folderShareExisting.append(row);
    }
}
async function lookupFolderShareUsers(query = '') {
    if (folderLookupController) folderLookupController.abort();
    folderLookupController = new AbortController();
    const response = await fetch('/php/folder_share_lookup.php', {
        method: 'POST', credentials: 'same-origin', signal: folderLookupController.signal,
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': folderShareModal.dataset.csrfToken },
        body: JSON.stringify({ folder_id: Number(document.getElementById('folderShareId').value), q: query }),
    });
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.error || 'Recherche impossible.');
    renderExistingFolderShares(data.shares || []);
    return data.results || [];
}
function renderFolderSuggestions(users) {
    folderShareSuggestions.replaceChildren();
    const available = users.filter(user => !selectedFolderRecipients.has(user.pseudo));
    available.forEach((user, index) => {
        const button = document.createElement('button'); button.type = 'button'; button.id = 'folderShareSuggestion' + index; button.className = 'folder-share-suggestion'; button.setAttribute('role', 'option'); button.setAttribute('aria-selected', index === folderSuggestionIndex ? 'true' : 'false');
        button.textContent = user.pseudo;
        button.addEventListener('mousedown', event => event.preventDefault());
        button.addEventListener('click', () => addFolderRecipient(user));
        folderShareSuggestions.append(button);
    });
    folderShareSuggestions.hidden = available.length === 0;
    folderShareRecipient.setAttribute('aria-expanded', available.length ? 'true' : 'false');
}
folderShareModal.addEventListener('show.bs.modal', async event => {
    const trigger = event.relatedTarget;
    if (!trigger) return;
    document.getElementById('folderShareId').value = trigger.dataset.folderId;
    document.getElementById('folderShareName').textContent = 'Dossier : ' + trigger.dataset.folderName;
    folderShareRecipient.value = '';
    document.getElementById('folderSharePermission').value = 'read';
    selectedFolderRecipients.clear(); renderFolderShareChips();
    folderShareExisting.textContent = 'Chargement des accès…';
    try { await lookupFolderShareUsers(''); } catch (error) { folderShareExisting.textContent = error.message; }
});
folderShareRecipient.addEventListener('input', () => {
    window.clearTimeout(folderLookupTimer);
    const query = folderShareRecipient.value.trim();
    folderSuggestionIndex = -1;
    if (query.length < 2) { folderShareSuggestions.hidden = true; folderShareRecipient.setAttribute('aria-expanded', 'false'); return; }
    folderLookupTimer = window.setTimeout(async () => {
        try { renderFolderSuggestions(await lookupFolderShareUsers(query)); }
        catch (error) { if (error.name !== 'AbortError') { folderShareSuggestions.textContent = error.message; folderShareSuggestions.hidden = false; } }
    }, 250);
});
folderShareRecipient.addEventListener('keydown', event => {
    const options = Array.from(folderShareSuggestions.querySelectorAll('[role="option"]'));
    if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && options.length) { event.preventDefault(); const direction = event.key === 'ArrowDown' ? 1 : -1; folderSuggestionIndex = (folderSuggestionIndex + direction + options.length) % options.length; renderFolderSuggestions(options.map(option => ({ pseudo: option.textContent, id: 0 }))); }
    else if (event.key === 'Enter' && folderSuggestionIndex >= 0 && options[folderSuggestionIndex]) { event.preventDefault(); const pseudo = options[folderSuggestionIndex].textContent; addFolderRecipient({ pseudo, id: 0 }); }
    else if (event.key === 'Escape') { folderShareSuggestions.hidden = true; folderShareRecipient.setAttribute('aria-expanded', 'false'); }
});

function openRenameModal(fileId, fileName) {
    document.getElementById('renameFileId').value = fileId;
    document.getElementById('renameFileName').textContent = fileName;
    document.getElementById('renameNewName').value = fileName;
    new bootstrap.Modal(document.getElementById('renameModal')).show();
}

function openMoveModal(fileId, fileName) {
    document.getElementById('moveFileId').value = fileId;
    document.getElementById('moveFileName').textContent = fileName;
    new bootstrap.Modal(document.getElementById('moveModal')).show();
}

let shareFileId = 0;
function formatLocalDateTimeInput(date) {
    const pad = value => String(value).padStart(2, '0');
    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()) + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
}
function shareFile(id, name) {
    shareFileId = id;
    document.getElementById('shareFileName').textContent = name;
    document.getElementById('shareResult').style.display = 'none';
    document.getElementById('shareBtn').disabled = false;
    const customExpiry = document.getElementById('shareCustomExpiry');
    customExpiry.value = '';
    const now = new Date();
    now.setMinutes(now.getMinutes() + 6);
    customExpiry.min = formatLocalDateTimeInput(now);
    const maximum = new Date();
    maximum.setFullYear(maximum.getFullYear() + 1);
    customExpiry.max = formatLocalDateTimeInput(maximum);
    new bootstrap.Modal(document.getElementById('shareModal')).show();
}
async function createShare() {
    const btn = document.getElementById('shareBtn');
    btn.disabled = true;
    const fd = new FormData();
    fd.append('action', 'create_share');
    fd.append('file_id', shareFileId);
    fd.append('expiry_hours', document.getElementById('shareExpiry').value);
    fd.append('custom_expiry_at', document.getElementById('shareCustomExpiry').value);
    fd.append('share_password', document.getElementById('sharePassword').value);
    fd.append('download_limit', document.getElementById('shareDownloadLimit').value);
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
</script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


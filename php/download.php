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
$files = $fm->getFiles($filters);
$totalFiles = $fm->countFiles($filters);
$totalPages = max(1, ceil($totalFiles / $perPage));
$extensions = $fm->getAvailableExtensions((int)$_SESSION['user_id']);
$allFolders = $fm->getFoldersForUpload($userId);
$canWriteCurrentFolder = $folderId === 0 || $fm->canWriteFolder($folderId, $userId);

$visibleFolderIds = array_fill_keys(array_map(static fn(array $folder): int => (int)$folder['id'], $folders), true);
$folderTree = [];
foreach ($folders as $folder) {
    $parentId = (int)($folder['parent_id'] ?? 0);
    if ($parentId > 0 && !isset($visibleFolderIds[$parentId])) $parentId = 0;
    $folderTree[$parentId][] = $folder;
}
$renderFolderTree = null;
$renderFolderTree = static function (int $parentId, int $depth = 0) use (&$renderFolderTree, &$folderTree, $folderId): string {
    $children = $folderTree[$parentId] ?? [];
    if ($children === []) return '';
    $html = '<ul class="explorer-folder-tree-list">';
    foreach ($children as $folder) {
        $id = (int)$folder['id'];
        $name = Ui::escape((string)$folder['name']);
        $isCurrent = $id === $folderId;
        $shared = in_array($folder['shared_permission'] ?? '', ['read', 'write'], true);
        $html .= '<li><a class="explorer-folder-link' . ($isCurrent ? ' is-current' : '') . '" href="/php/download.php?folder=' . $id . '"' . ($isCurrent ? ' aria-current="page"' : '') . ' title="' . $name . '">';
        $html .= '<i class="bi ' . ($shared ? 'bi-folder-symlink' : 'bi-folder2') . '" aria-hidden="true"></i><span>' . $name . '</span>';
        $html .= '<small>' . (int)($folder['file_count'] ?? 0) . '</small></a>';
        if ($depth < 12) $html .= $renderFolderTree($id, $depth + 1);
        $html .= '</li>';
    }
    return $html . '</ul>';
};

$breadcrumbs = [['id' => 0, 'name' => 'Mes fichiers']];
if ($currentFolder) {
    $folderChain = [];
    $cursor = $currentFolder;
    $visitedFolders = [];
    while ($cursor && !isset($visitedFolders[(int)$cursor['id']]) && count($folderChain) < 20) {
        $cursorId = (int)$cursor['id'];
        $visitedFolders[$cursorId] = true;
        array_unshift($folderChain, ['id' => $cursorId, 'name' => (string)$cursor['name']]);
        $parentId = (int)($cursor['parent_id'] ?? 0);
        if ($parentId <= 0) break;
        $parent = $fm->getFolderById($parentId);
        if (!$parent || !$fm->canAccessFolder($parent, $userId)) break;
        $cursor = $parent;
    }
    $breadcrumbs = array_merge($breadcrumbs, $folderChain);
}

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

<main class="container-fluid px-3 px-lg-4 py-4 cloud-explorer">
    <?= Ui::renderFlashMessages() ?>

    <header class="explorer-heading fade-in">
        <div class="explorer-heading-copy">
            <span class="explorer-eyebrow"><i class="bi bi-cloud" aria-hidden="true"></i> Espace personnel</span>
            <h1><?= $currentFolder ? Ui::escape($currentFolder['name']) : 'Mes fichiers' ?></h1>

        </div>
        <div class="explorer-heading-actions">
            <?php if ($canWriteCurrentFolder): ?>
                <a href="/php/upload.php<?= $folderId > 0 ? '?folder=' . $folderId : '' ?>" class="btn-modern btn-primary-modern">
                    <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i><span>Importer</span>
                </a>
                <button type="button" class="btn-modern btn-outline-modern" data-bs-toggle="modal" data-bs-target="#newFolderModal">
                    <i class="bi bi-folder-plus" aria-hidden="true"></i><span>Nouveau dossier</span>
                </button>
            <?php elseif ($currentFolder): ?>
                <span class="explorer-readonly"><i class="bi bi-eye" aria-hidden="true"></i> Lecture seule</span>
            <?php endif; ?>
        </div>
    </header>

    <div class="explorer-layout">
        <button class="tree-button btn-modern btn-outline-modern" aria-expanded="false" aria-controls="folderNav" type="button"><i class="bi bi-diagram-2"></i> Parcourir les dossiers</button>
        <aside id="folderNav" class="explorer-sidebar" aria-label="Navigation dans les dossiers">
            <a href="/php/download.php" class="explorer-root-link<?= $folderId === 0 ? ' is-current' : '' ?>"<?= $folderId === 0 ? ' aria-current="page"' : '' ?>>
                <i class="bi bi-house-door" aria-hidden="true"></i><span>Mes fichiers</span>
            </a>
            <div class="explorer-sidebar-heading">
                <span>Dossiers</span><span class="explorer-sidebar-count"><?= count($folders) ?></span>
            </div>
            <nav class="explorer-tree" aria-label="Arborescence des dossiers">
                <?php $folderTreeMarkup = $renderFolderTree(0); ?>
                <?php if ($folderTreeMarkup !== ''): ?>
                    <?= $folderTreeMarkup ?>
                <?php else: ?>
                    <p class="explorer-tree-empty">Aucun dossier pour le moment.</p>
                <?php endif; ?>
            </nav>
            <a href="/php/shares.php" class="explorer-sidebar-link"><i class="bi bi-link-45deg" aria-hidden="true"></i> Mes liens de partage</a>
        </aside>

        <section class="explorer-main" aria-label="Contenu du dossier">
            <?php if ($folderId): ?><nav class="explorer-breadcrumb" aria-label="Fil d’Ariane">
                <?php foreach ($breadcrumbs as $index => $crumb): ?>
                    <?php if ($index > 0): ?><i class="bi bi-chevron-right" aria-hidden="true"></i><?php endif; ?>
                    <?php if ($index === count($breadcrumbs) - 1): ?>
                        <span aria-current="page"><?= Ui::escape($crumb['name']) ?></span>
                    <?php else: ?>
                        <a href="<?= $crumb['id'] > 0 ? '/php/download.php?folder=' . (int)$crumb['id'] : '/php/download.php' ?>"><?= Ui::escape($crumb['name']) ?></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav><?php endif; ?>

            <?php if ($currentFolder && !$canWriteCurrentFolder): ?>
                <div class="explorer-notice"><i class="bi bi-info-circle" aria-hidden="true"></i> Vous consultez un dossier partagé en lecture seule.</div>
            <?php endif; ?>

            <div class="explorer-toolbar">
                <form method="GET" action="/php/download.php" class="explorer-filter-form" role="search">
                    <?php if ($folderId): ?><input type="hidden" name="folder" value="<?= $folderId ?>"><?php endif; ?>
                    <div class="explorer-search">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <label class="visually-hidden" for="fileSearch">Rechercher un fichier</label>
                        <input id="fileSearch" type="search" name="q" value="<?= Ui::escape($search) ?>" placeholder="Rechercher dans ce dossier…" autocomplete="off">
                    </div>
                    <div class="file-filter-select explorer-sort">
                        <i class="bi bi-sort-down" aria-hidden="true"></i>
                        <label class="visually-hidden" for="fileSort">Trier les fichiers</label>
                        <select id="fileSort" name="sort" class="form-control-modern">
                            <?php foreach ($sortLabels as $value => $label): ?>
                                <option value="<?= Ui::escape($value) ?>" <?= $sort === $value ? 'selected' : '' ?>><?= Ui::escape($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="file-filter-select explorer-type-filter">
                        <i class="bi bi-file-earmark" aria-hidden="true"></i>
                        <label class="visually-hidden" for="fileExtension">Filtrer par type</label>
                        <select id="fileExtension" name="ext" class="form-control-modern">
                            <option value="">Tous les types</option>
                            <?php foreach ($extensions as $extension): ?>
                                <option value="<?= Ui::escape($extension['file_extension']) ?>" <?= $ext === $extension['file_extension'] ? 'selected' : '' ?>>
                                    .<?= Ui::escape($extension['file_extension']) ?> (<?= (int)$extension['count'] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="explorer-search-submit" aria-label="Appliquer la recherche et les filtres" title="Rechercher">
                        <i class="bi bi-arrow-right" aria-hidden="true"></i>
                    </button>
                    <?php if ($hasActiveFilters): ?>
                        <a href="<?= Ui::escape($resetFiltersUrl) ?>" class="explorer-reset" title="Effacer les filtres"><i class="bi bi-x-lg" aria-hidden="true"></i><span>Effacer</span></a>
                    <?php endif; ?>
                </form>
            </div>

            <div class="explorer-list-card">
                <div class="explorer-list-toolbar">
                    <div class="explorer-list-summary">
                        <strong><?= count($foldersHere) ?> dossier<?= count($foldersHere) === 1 ? '' : 's' ?></strong>
                        <span aria-hidden="true">·</span>
                        <strong><?= $totalFiles ?> fichier<?= $totalFiles === 1 ? '' : 's' ?></strong>
                    </div>
                    <div class="view-switch" role="group" aria-label="Affichage" hidden>
                        <button type="button" data-layout="list" aria-label="Liste" title="Liste"><i class="bi bi-list-ul"></i></button>
                        <button type="button" data-layout="grid" aria-label="Grille" title="Grille"><i class="bi bi-grid"></i></button>
                    </div>
                </div>

                <?php if ($foldersHere === [] && $files === []): ?>
                    <div class="explorer-empty">
                        <span class="explorer-empty-icon"><i class="bi <?= $hasActiveFilters ? 'bi-search' : 'bi-folder2-open' ?>" aria-hidden="true"></i></span>
                        <h2><?= $hasActiveFilters ? 'Aucun résultat' : 'Ce dossier est vide' ?></h2>
                        <p><?= $hasActiveFilters ? 'Modifiez la recherche ou les filtres pour retrouver vos fichiers.' : 'Importez un fichier ou créez un dossier pour commencer.' ?></p>
                        <?php if (!$hasActiveFilters && $canWriteCurrentFolder): ?>
                            <a href="/php/upload.php<?= $folderId > 0 ? '?folder=' . $folderId : '' ?>" class="btn-modern btn-primary-modern"><i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Importer un fichier</a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="explorer-table-wrap">
                        <table class="table-modern explorer-table">
                            <thead>
                                <tr>
                                    <th scope="col">Nom</th>
                                    <th scope="col">Type</th>
                                    <th scope="col">Taille</th>
                                    <th scope="col">Propriétaire</th>
                                    <th scope="col">Date</th>
                                    <th scope="col"><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($foldersHere): ?><tr class="group-title"><th colspan="6" scope="rowgroup">Dossiers</th></tr><?php endif; ?>
                                <?php foreach ($foldersHere as $folder): ?>
                                    <?php
                                    $folderOwner = (int)$folder['user_id'] === $userId ? 'Vous' : (string)($folder['owner_name'] ?? 'Utilisateur CloudDrop');
                                    $folderShared = in_array($folder['shared_permission'] ?? '', ['read', 'write'], true);
                                    ?>
                                    <tr class="explorer-folder-row">
                                        <td data-label="Nom">
                                            <div class="explorer-name-cell">
                                                <span class="explorer-item-icon is-folder"><i class="bi bi-folder-fill" aria-hidden="true"></i></span>
                                                <div class="explorer-name-copy">
                                                    <a class="explorer-item-name" href="/php/download.php?folder=<?= (int)$folder['id'] ?>"><?= Ui::escape($folder['name']) ?></a>
                                                    <span class="explorer-item-detail">
                                                        <?= (int)$folder['file_count'] ?> fichier<?= (int)$folder['file_count'] === 1 ? '' : 's' ?>
                                                        <?php if ($folderShared): ?> · Partagé par <?= Ui::escape($folderOwner) ?><?= $folder['shared_permission'] === 'read' ? ' (lecture seule)' : '' ?><?php endif; ?>
                                                    </span>
                                                </div>
                                            </div>
                                        </td>
                                        <td data-label="Type"><span class="explorer-type-label"><i class="bi bi-folder2" aria-hidden="true"></i> Dossier</span></td>
                                        <td data-label="Taille" class="explorer-muted">-</td>
                                        <td data-label="Propriétaire"><?= Ui::escape($folderOwner) ?></td>
                                        <td data-label="Date"><?= !empty($folder['created_at']) ? Ui::formatDate($folder['created_at'], 'd/m/Y') : '-' ?></td>
                                        <td data-label="Actions">
                                            <div class="explorer-row-actions">
                                                <?php if (!empty($folder['can_manage_share'])): ?>
                                                    <button type="button" class="explorer-icon-button" data-bs-toggle="modal" data-bs-target="#folderShareModal"
                                                        data-folder-id="<?= (int)$folder['id'] ?>" data-folder-name="<?= Ui::escape($folder['name']) ?>"
                                                        title="Gérer les accès" aria-label="Gérer les accès au dossier <?= Ui::escape($folder['name']) ?>">
                                                        <i class="bi bi-person-plus" aria-hidden="true"></i>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if ((int)$folder['user_id'] === $userId): ?>
                                                    <form method="POST" action="/php/actions.php" data-confirm="Supprimer ce dossier ? Les fichiers seront déplacés à la racine." data-confirm-title="Supprimer le dossier" data-confirm-tone="danger" data-confirm-button="Supprimer">
                                                        <?= Auth::csrfField() ?>
                                                        <input type="hidden" name="action" value="delete_folder">
                                                        <input type="hidden" name="folder_id" value="<?= (int)$folder['id'] ?>">
                                                        <button type="submit" class="explorer-icon-button is-danger" title="Supprimer le dossier" aria-label="Supprimer le dossier <?= Ui::escape($folder['name']) ?>">
                                                            <i class="bi bi-trash3" aria-hidden="true"></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if ($files === []): ?>
                                    <tr><td class="explorer-no-files" colspan="6"><?= $hasActiveFilters ? 'Aucun fichier ne correspond aux filtres.' : 'Aucun fichier dans ce dossier.' ?></td></tr>
                                <?php endif; ?>

                                <?php if ($files): ?><tr class="group-title"><th colspan="6" scope="rowgroup"><?= $hasActiveFilters ? 'Résultats' : 'Fichiers' ?></th></tr><?php endif; ?>
                                <?php foreach ($files as $file): ?>
                                    <?php
                                    $canWriteFile = $fm->canWriteFile($file, $userId);
                                    $canManageFile = (int)$file['user_id'] === $userId;
                                    $available = !empty($file['storage_available']);
                                    ?>
                                    <tr class="explorer-file-row<?= $available ? '' : ' file-row-unavailable' ?>">
                                        <td data-label="Nom">
                                            <div class="explorer-name-cell">
                                                <span class="explorer-item-icon is-file"><?= FileManager::getFileIcon($file['file_extension']) ?></span>
                                                <div class="explorer-name-copy">
                                                    <?php if ($available): ?>
                                                        <a class="explorer-item-name" href="/php/download_file.php?id=<?= (int)$file['id'] ?>" title="Télécharger <?= Ui::escape($file['original_name']) ?>"><?= Ui::escape($file['original_name']) ?></a>
                                                    <?php else: ?>
                                                        <span class="explorer-item-name is-unavailable"><?= Ui::escape($file['original_name']) ?></span>
                                                    <?php endif; ?>
                                                    <span class="explorer-item-detail">
                                                        <?php if (!$available): ?><span class="explorer-availability"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= FileScan::clean($file) ? 'Fichier indisponible' : FileScan::label($file) ?></span>
                                                        <?php else: ?>Ajouté le <?= Ui::formatDate($file['uploaded_at'], 'd/m/Y à H:i') ?> · <?= FileScan::label($file) ?><?php endif; ?>
                                                        <?php if (($file['risk_level'] ?? 'normal') === 'elevated'): ?><span class="file-risk-badge"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> Exécutable / Script / Archive</span><?php endif; ?>
                                                    </span>
                                                    <?php if (preg_match('/^[a-f0-9]{64}$/D', (string)($file['sha256'] ?? ''))): ?><details class="file-hash-details"><summary>SHA-256</summary><code><?= Ui::escape((string)$file['sha256']) ?></code></details><?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td data-label="Type"><span class="explorer-type-label"><i class="bi bi-file-earmark" aria-hidden="true"></i> .<?= Ui::escape($file['file_extension']) ?></span></td>
                                        <td data-label="Taille"><?= FileManager::formatBytes((int)$file['file_size']) ?></td>
                                        <td data-label="Propriétaire">
                                            <span class="explorer-owner">
                                                <?= Avatar::render($file['uploader_avatar_filename'] ?? null, (int)($file['user_id'] ?? 0), (string)($file['uploader_name'] ?? '?'), 'avatar avatar-sm') ?>
                                                <span><?= Ui::escape($file['uploader_name'] ?? 'Inconnu') ?></span>
                                            </span>
                                        </td>
                                        <td data-label="Date"><?= Ui::formatDate($file['uploaded_at'], 'd/m/Y H:i') ?></td>
                                        <td data-label="Actions">
                                            <div class="explorer-row-actions">
                                                <?php if ($available && FileScan::clean($file) && $fm->isPreviewable($file['file_extension'], $file['mime_type'] ?? null)): ?>
                                                    <a href="/php/preview.php?id=<?= (int)$file['id'] ?>" class="explorer-icon-button" title="Aperçu" aria-label="Prévisualiser <?= Ui::escape($file['original_name']) ?>"><i class="bi bi-eye" aria-hidden="true"></i></a>
                                                <?php endif; ?>
                                                <?php if ($available): ?>
                                                    <a href="/php/download_file.php?id=<?= (int)$file['id'] ?>" class="explorer-icon-button" title="Télécharger" aria-label="Télécharger <?= Ui::escape($file['original_name']) ?>"><i class="bi bi-download" aria-hidden="true"></i></a>
                                                <?php endif; ?>
                                                <?php if ($available && $canManageFile && FileScan::shareable($file)): ?>
                                                    <button type="button" class="explorer-icon-button" title="Créer un lien de partage"
                                                        data-file-action="share" data-file-id="<?= (int)$file['id'] ?>" data-file-name="<?= Ui::escape($file['original_name']) ?>" data-file-risk="<?= ($file['risk_level'] ?? 'normal') === 'elevated' ? 'elevated' : 'normal' ?>"
                                                        aria-label="Partager <?= Ui::escape($file['original_name']) ?>"><i class="bi bi-share" aria-hidden="true"></i></button>
                                                <?php endif; ?>
                                                <?php if ($available && $canWriteFile): ?>
                                                    <button type="button" class="explorer-icon-button" title="Renommer"
                                                        data-file-action="rename" data-file-id="<?= (int)$file['id'] ?>" data-file-name="<?= Ui::escape($file['original_name']) ?>"
                                                        aria-label="Renommer <?= Ui::escape($file['original_name']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></button>
                                                    <button type="button" class="explorer-icon-button" title="Déplacer"
                                                        data-file-action="move" data-file-id="<?= (int)$file['id'] ?>" data-file-name="<?= Ui::escape($file['original_name']) ?>"
                                                        aria-label="Déplacer <?= Ui::escape($file['original_name']) ?>"><i class="bi bi-folder-symlink" aria-hidden="true"></i></button>
                                                <?php endif; ?>
                                                <?php if ($canWriteFile): ?>
                                                    <form method="POST" action="/php/actions.php" data-confirm="Supprimer ce fichier ?" data-confirm-title="Supprimer le fichier" data-confirm-tone="danger" data-confirm-button="Supprimer">
                                                        <?= Auth::csrfField() ?>
                                                        <input type="hidden" name="action" value="delete_file">
                                                        <input type="hidden" name="file_id" value="<?= (int)$file['id'] ?>">
                                                        <button type="submit" class="explorer-icon-button is-danger" title="Supprimer" aria-label="Supprimer <?= Ui::escape($file['original_name']) ?>"><i class="bi bi-trash3" aria-hidden="true"></i></button>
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

                <?php if ($totalPages > 1): ?>
                    <nav class="explorer-pagination" aria-label="Pagination des fichiers">
                        <span>Page <?= $page ?> sur <?= (int)$totalPages ?></span>
                        <div class="pagination-modern">
                            <?php if ($page > 1): ?><a href="?<?= Ui::escape(http_build_query(array_merge($_GET, ['page' => $page - 1]))) ?>" aria-label="Page précédente"><i class="bi bi-chevron-left" aria-hidden="true"></i></a><?php endif; ?>
                            <?php $startPage = max(1, $page - 2); $endPage = min($totalPages, $page + 2); for ($pageNumber = $startPage; $pageNumber <= $endPage; $pageNumber++): ?>
                                <?php if ($pageNumber === $page): ?><span class="active" aria-current="page"><?= $pageNumber ?></span>
                                <?php else: ?><a href="?<?= Ui::escape(http_build_query(array_merge($_GET, ['page' => $pageNumber]))) ?>"><?= $pageNumber ?></a><?php endif; ?>
                            <?php endfor; ?>
                            <?php if ($page < $totalPages): ?><a href="?<?= Ui::escape(http_build_query(array_merge($_GET, ['page' => $page + 1]))) ?>" aria-label="Page suivante"><i class="bi bi-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            </div>
        </section>
    </div>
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
                        <div id="folderSharePermission"><strong>Droits accordés</strong><?= Ui::permissionChoices() ?></div>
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
                                        - <?= Ui::escape($f['owner_name']) ?>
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
<script src="<?= Ui::asset('/js/file-filters.js') ?>" defer></script>
<script<?= Ui::cspNonceAttribute() ?>>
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
        const choices = document.querySelector('#folderSharePermission .permission-choices').cloneNode(true);
        choices.setAttribute('aria-label', 'Droits pour ' + share.recipient_name);
        choices.querySelectorAll('input').forEach(input => { input.checked = input.value === share.permission; });
        const save = document.createElement('button'); save.type = 'submit'; save.className = 'btn-modern btn-outline-modern btn-sm'; save.textContent = 'Enregistrer'; permissions.append(choices, save);
        const removeForm = document.createElement('form'); removeForm.method = 'POST'; removeForm.action = '/php/actions.php';
        removeForm.dataset.confirm = 'Révoquer l’accès de ' + share.recipient_name + ' ?';
        removeForm.dataset.confirmTitle = 'Révoquer le partage';
        removeForm.dataset.confirmTone = 'danger';
        removeForm.dataset.confirmButton = 'Révoquer';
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
    document.querySelector('#folderSharePermission input[value=read]').checked = true;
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
    const now = new Date();
    now.setMinutes(now.getMinutes() + 6);
    customExpiry.min = formatLocalDateTimeInput(now);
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
document.querySelectorAll('[data-file-action]').forEach(button => {
    button.addEventListener('click', () => {
        const fileId = Number(button.dataset.fileId);
        const fileName = button.dataset.fileName || '';
        if (button.dataset.fileAction === 'share') {
            shareFile(fileId, fileName, button.dataset.fileRisk === 'elevated');
        } else if (button.dataset.fileAction === 'rename') {
            openRenameModal(fileId, fileName);
        } else if (button.dataset.fileAction === 'move') {
            openMoveModal(fileId, fileName);
        }
    });
});
document.querySelector('[data-create-share]')?.addEventListener('click', createShare);
document.querySelector('[data-copy-share-link]')?.addEventListener('click', copyShareLink);
</script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


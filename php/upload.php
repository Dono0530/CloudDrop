<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireLogin();

require_once __DIR__ . '/../includes/FileManager.php';
$fm = new FileManager();
$folders = $fm->getFoldersForUpload((int)$_SESSION['user_id']);
$folderIds = array_fill_keys(array_map(static fn(array $folder): int => (int)$folder['id'], $folders), true);
$folderChildren = [];
foreach ($folders as $folder) {
    $parentId = (int)($folder['parent_id'] ?? 0);
    if ($parentId > 0 && !isset($folderIds[$parentId])) $parentId = 0;
    $folderChildren[$parentId][] = $folder;
}
foreach ($folderChildren as &$children) {
    usort($children, static fn(array $a, array $b): int => strcasecmp((string)$a['name'], (string)$b['name']));
}
unset($children);
$folderOptions = [];
$seenFolderIds = [];
$appendFolderOptions = function (int $parentId, int $depth = 0) use (&$appendFolderOptions, &$folderOptions, &$seenFolderIds, $folderChildren): void {
    foreach ($folderChildren[$parentId] ?? [] as $folder) {
        $id = (int)$folder['id'];
        if (isset($seenFolderIds[$id])) continue;
        $seenFolderIds[$id] = true;
        $prefix = $depth > 0 ? str_repeat('　', min($depth, 8)) . '↳ ' : '';
        $count = (int)($folder['file_count'] ?? 0);
        $folderOptions[] = ['id' => $id, 'parent_id' => $parentId, 'depth' => $depth,
            'label' => $prefix . (string)$folder['name'] . ' (' . $count . ' fichier' . ($count > 1 ? 's' : '') . ')'];
        $appendFolderOptions($id, $depth + 1);
    }
};
$appendFolderOptions(0);
$selectedFolder = (int)($_GET['folder'] ?? 0);
if ($selectedFolder > 0 && !isset($folderIds[$selectedFolder])) $selectedFolder = 0;
$storageQuota = $fm->getUserStorageQuota((int)$_SESSION['user_id']);
$storageUsed = $fm->getUserStorageUsage((int)$_SESSION['user_id']);
$storagePercent = min(100, (int)floor(($storageUsed / $storageQuota) * 100));
$uploadsDisabled = !Auth::isAdmin() && SiteControl::settings()['uploads_disabled'] === '1';
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <meta name="csrf-token" content="<?= Ui::escape($_SESSION[CSRF_TOKEN_NAME]) ?>">
    <script type="application/json" id="uploadConfig"><?= json_encode([
        'chunk_size' => CHUNK_SIZE,
        'max_file_size' => MAX_FILE_SIZE,
        'concurrent_limit' => UPLOAD_CONCURRENT_LIMIT,
        'chunk_concurrency' => UPLOAD_CHUNK_CONCURRENCY,
        'adaptive' => in_array((int)$_SESSION['user_id'], UPLOAD_V2_USERS, true),
        'resume_ttl_seconds' => UPLOAD_RESUME_TTL,
        'user_id' => (int)$_SESSION['user_id'],
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <script type="application/json" id="fileIconConfig"><?= json_encode(FileManager::getFileIconClasses(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <title>Upload - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>

<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>

<main class="container-fluid px-4 py-4 transfer-page">
    <div class="page-header fade-in">
        <h1><i class="bi bi-cloud-arrow-up"></i> Importer des fichiers</h1>
        <p>Choisissez un dossier, puis ajoutez vos fichiers.</p>
    </div>

    <div class="card-modern quota-panel fade-in" aria-label="Utilisation du stockage">
        <div class="card-body-modern">
            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-2">
                <strong><i class="bi bi-hdd" aria-hidden="true"></i> Stockage de votre compte</strong>
                <span><?= FileManager::formatBytes($storageUsed) ?> utilisés sur <?= FileManager::formatBytes($storageQuota) ?></span>
            </div>
            <div class="progress-modern" role="progressbar" aria-label="Espace utilisé" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $storagePercent ?>">
                <div class="progress-bar-modern" style="width:<?= $storagePercent ?>%"></div>
            </div>
            <small class="d-block mt-2 text-muted">Espace restant : <?= FileManager::formatBytes(max(0, $storageQuota - $storageUsed)) ?></small>
        </div>
    </div>

    <div id="uploadDisabledNotice" class="alert-modern alert-warning-modern mb-4" role="status" <?= $uploadsDisabled ? '' : 'hidden' ?>>
        <i class="bi bi-pause-circle-fill"></i>
        <div><strong>Uploads temporairement désactivés.</strong> L’envoi reprendra lorsque l’administrateur les réactivera.</div>
    </div>

    <section id="uploadResumeNotice" class="card-modern mb-4" aria-labelledby="resumeTitle" hidden>
        <div class="card-body-modern">
            <h2 class="h5" id="resumeTitle">Envois à reprendre</h2>
            <p class="small text-muted">Cliquez sur « Reprendre ». Si le navigateur n’a plus accès au fichier, sélectionnez-le à nouveau. Les morceaux sont supprimés après 10 minutes d’inactivité.</p>
            <div id="resumeList"></div>
            <input type="file" id="resumeFileInput" hidden>
        </div>
    </section>

    <div class="card-modern fade-in fade-in-delay-1" data-uploads-disabled="<?= $uploadsDisabled ? '1' : '0' ?>">
        <div class="card-body-modern">
            <!-- Destination de l’upload -->
            <div class="form-group-modern mb-3 upload-destination">
                <label for="folderSelect"><i class="bi bi-folder" aria-hidden="true"></i> Destination</label>
                <div class="upload-destination-controls">
                    <select id="folderSelect" class="form-control-modern">
                        <option value="0" data-depth="0" data-parent-id="0">Répertoire principal</option>
                        <?php foreach ($folderOptions as $option): ?>
                            <option value="<?= (int)$option['id'] ?>" data-depth="<?= (int)$option['depth'] ?>" data-parent-id="<?= (int)$option['parent_id'] ?>" <?= $selectedFolder === (int)$option['id'] ? 'selected' : '' ?>><?= Ui::escape($option['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="btn-modern btn-outline-modern" id="toggleInlineFolderForm" aria-expanded="false" aria-controls="inlineFolderForm">
                        <i class="bi bi-folder-plus" aria-hidden="true"></i> Nouveau dossier
                    </button>
                </div>
                <small class="text-muted d-block mt-2">Les fichiers restent privés. Vous pourrez les partager ensuite à une personne ou par lien sécurisé.</small>
                <form id="inlineFolderForm" class="upload-folder-create" hidden>
                    <div class="form-group-modern">
                        <label for="inlineFolderName">Nom du dossier</label>
                        <input id="inlineFolderName" class="form-control-modern" type="text" maxlength="255" required autocomplete="off" placeholder="Ex. Documents">
                    </div>
                    <div class="form-group-modern">
                        <label for="inlineFolderParent">Créer dans</label>
                        <select id="inlineFolderParent" class="form-control-modern">
                            <option value="0" data-depth="0">Racine</option>
                            <?php foreach ($folderOptions as $option): ?>
                                <option value="<?= (int)$option['id'] ?>" data-depth="<?= (int)$option['depth'] ?>"><?= Ui::escape($option['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="d-flex gap-2 flex-wrap align-items-center">
                        <button type="submit" class="btn-modern btn-primary-modern" id="createInlineFolderBtn"><i class="bi bi-check-lg" aria-hidden="true"></i> Créer et sélectionner</button>
                        <button type="button" class="btn-modern btn-ghost" id="cancelInlineFolder">Annuler</button>
                        <span id="inlineFolderStatus" class="text-muted small" role="status" aria-live="polite"></span>
                    </div>
                </form>
            </div>

            <!-- Drop Zone -->
            <div class="upload-zone" id="dropZone">
                <input type="file" id="fileInput" multiple>
                <i class="bi bi-cloud-arrow-up-fill upload-icon-bi"></i>
                <div class="upload-text">Glissez vos fichiers ici</div>
                <div class="upload-hint">100 Go maximum par fichier. CloudDrop ne vérifie pas les fichiers avec un antivirus. Vous êtes responsable de leur contrôle avant de les ouvrir ou de les partager.</div>
                <div id="uploadZoneDisabledMessage" class="upload-zone-disabled-message" role="status" aria-live="polite" <?= $uploadsDisabled ? '' : 'hidden' ?>>
                    <i class="bi bi-pause-circle-fill" aria-hidden="true"></i>
                    <span>Les envois sont temporairement désactivés par l’administrateur.</span>
                </div>
                <button type="button" id="chooseFilesBtn" class="btn-modern btn-outline-modern mt-3">
                    <i class="bi bi-folder2-open" aria-hidden="true"></i> Choisir des fichiers
                </button>
            </div>

            <!-- File Queue -->
            <div id="fileQueue" class="mt-4"></div>

            <!-- Global Progress -->
            <div id="globalProgress" class="mt-4" style="display:none;">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span id="globalProgressLabel" style="font-size:0.9rem;font-weight:500;">Envoi en cours...</span>
                    <span id="globalProgressPercent" style="font-size:0.85rem;color:var(--text-muted);">0%</span>
                </div>
                <div class="progress-modern progress-large">
                    <div class="progress-bar-modern" id="globalProgressBar" style="width:0%"></div>
                </div>
                <div id="globalProgressInfo" style="font-size:0.8rem;color:var(--text-muted);margin-top:0.4rem;"></div>
            </div>

            <!-- Actions -->
            <div class="mt-4 d-flex justify-content-between align-items-center">
                <button id="clearBtn" class="btn-modern btn-ghost" style="display:none;">
                    <i class="bi bi-x-circle"></i> Tout effacer
                </button>
                <div class="d-flex gap-2 ms-auto">
                    <button id="cancelBtn" class="btn-modern btn-danger-modern" style="display:none;">
                        <i class="bi bi-pause-circle"></i> Mettre en pause
                    </button>
                    <button id="uploadBtn" class="btn-modern btn-primary-modern btn-lg" disabled>
                        <i class="bi bi-upload"></i> Lancer le transfert
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Info -->
    <details class="card-modern transfer-help"><summary>Comment reprendre un transfert ?</summary>
        <div class="card-body-modern">
            <div class="alert-modern alert-info-modern">
                <i class="bi bi-info-circle-fill"></i>
                <div>
                    <strong>Bon à savoir :</strong>
                    L'upload se fait par morceaux chiffrés de 8 Mio, avec deux morceaux envoyés en parallèle par fichier.
                    Si vous rechargez la page ou perdez la connexion, vous avez 10 minutes pour reprendre l’envoi. Sur ce navigateur, CloudDrop conserve une référence au fichier si vous l’autorisez. Sinon, sélectionnez le même fichier.
                </div>
            </div>
        </div>
    </details>
</main>

<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/upload.js') ?>"></script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


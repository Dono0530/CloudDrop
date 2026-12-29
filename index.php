<?php
/**
 * PAGE D'ACCUEIL - CloudDrop
 */
require_once __DIR__ . '/config/init.php';
require_once __DIR__ . '/includes/Auth.php';

$loggedIn = Auth::isLoggedIn();
if ($loggedIn && ($_SESSION['desktop_link'][2] ?? 0) > time()) {
    header('Location: /php/desktop_login.php');
    exit;
}

require_once __DIR__ . '/includes/FileManager.php';
require_once __DIR__ . '/includes/Avatar.php';
$fm = new FileManager();
$stats = $fm->getGlobalStats();
$recentFilters = ['limit' => 5, 'sort' => 'date_desc'];
// Le rôle admin ne donne pas accès aux fichiers privés : l'accueil respecte
// donc exactement les mêmes droits que la page « Fichiers ».
if ($loggedIn) {
    $recentFilters['visible_to_user_id'] = (int)$_SESSION['user_id'];
}
$recentFiles = $loggedIn ? $fm->getFiles($recentFilters) : [];
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <title>CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>

<?php require __DIR__ . '/includes/SiteHeader.php'; ?>

<main class="container-fluid home-page px-4 py-5">
    <div class="row justify-content-center mb-5">
        <div class="col-12 fade-in home-hero">
            <h1 class="home-hero-title">
                Partagez vos fichiers,<br>en toute simplicité
            </h1>
            <p class="home-hero-copy">
                Gardez vos fichiers privés, organisez vos dossiers et choisissez avec qui les partager.
            </p>
            <?php if ($loggedIn): ?>
                <div class="d-flex gap-3 justify-content-center flex-wrap">
                    <a href="/upload" class="btn-modern btn-primary-modern btn-lg">
                        <i class="bi bi-cloud-arrow-up"></i> Importer un fichier
                    </a>
                    <a href="/fichiers" class="btn-modern btn-outline-modern btn-lg">
                        <i class="bi bi-folder2-open"></i> Parcourir les fichiers
                    </a>
                </div>
            <?php else: ?>
                <div class="d-flex gap-3 justify-content-center flex-wrap">
                    <a href="/inscription" class="btn-modern btn-primary-modern btn-lg">
                        <i class="bi bi-rocket-takeoff"></i> Créer un compte
                    </a>
                    <a href="/connexion" class="btn-modern btn-outline-modern btn-lg">
                        <i class="bi bi-key"></i> Se connecter
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="row g-4 mb-5 justify-content-center fade-in fade-in-delay-1">
        <div class="col-6 col-md-3">
            <div class="stat-card stat-primary">
                <div class="stat-icon"><i class="bi bi-folder-fill"></i></div>
                <div class="stat-value"><?= $stats['total_files'] ?></div>
                <div class="stat-label">Fichiers</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card stat-accent">
                <div class="stat-icon"><i class="bi bi-hdd-fill"></i></div>
                <div class="stat-value"><?= FileManager::formatBytes($stats['total_size']) ?></div>
                <div class="stat-label">Stockage utilisé</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card stat-success">
                <div class="stat-icon"><i class="bi bi-people-fill"></i></div>
                <div class="stat-value"><?= $stats['total_users'] ?></div>
                <div class="stat-label">Utilisateurs</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card stat-warning">
                <div class="stat-icon"><i class="bi bi-shield-check"></i></div>
                <div class="stat-value">AES-256</div>
                <div class="stat-label">Chiffrement</div>
            </div>
        </div>
    </div>

    <?php
    require_once __DIR__.'/includes/WindowsRelease.php';
    $windows = WindowsRelease::current()['release'] ?? null;
    if ($windows): ?>
    <section class="card-modern windows-release mb-5" aria-labelledby="windows-title">
        <div>
            <h2 id="windows-title"><i class="bi bi-windows" aria-hidden="true"></i> CloudDrop pour Windows</h2>
            <p>Synchronisez vos dossiers entre vos PC, même quand la fenêtre est fermée.</p>
            <small>Version <?= Ui::escape($windows['version']) ?> · <?= FileManager::formatBytes($windows['size']) ?> · Windows 10 ou 11, 64 bits</small>
        </div>
        <a class="btn-modern btn-primary-modern" href="/php/windows.php?v=<?= rawurlencode($windows['version']) ?>" download="CloudDrop-Setup.exe">
            <i class="bi bi-download" aria-hidden="true"></i> Télécharger pour Windows
        </a>
        <details id="installation-windows">
            <summary>Guide d’installation</summary>
            <ol>
                <li>Quittez CloudDrop depuis le nuage près de l’horloge si une ancienne version est ouverte.</li>
                <li>Ouvrez CloudDrop-Setup.exe et suivez les étapes de l’assistant.</li>
                <li>Lancez CloudDrop, puis autorisez le PC dans votre navigateur.</li>
                <li>Dans Synchronisation, ajoutez un dossier. Sur l’autre PC, choisissez Synchroniser sur ce PC et sélectionnez un dossier vide.</li>
            </ol>
        </details>
        <div class="windows-checksum"><strong>SHA-256</strong> <code><?= Ui::escape($windows['sha256']) ?></code></div>
    </section>
    <?php endif; ?>

    <?php if (!empty($recentFiles)): ?>
    <div class="row justify-content-center fade-in fade-in-delay-2">
        <div class="col-lg-10">
            <div class="card-modern">
                <div class="card-header-modern">
                    <i class="bi bi-clock-history"></i> Fichiers récents
                    <a href="/fichiers" class="btn-modern btn-ghost btn-sm ms-auto">Voir tout <i class="bi bi-arrow-right"></i></a>
                </div>
                <div class="card-body-modern p-0">
                    <?php foreach ($recentFiles as $file): ?>
                    <div class="file-item <?= empty($file['storage_available']) ? 'file-row-unavailable' : '' ?>">
                        <div class="file-icon"><?= FileManager::getFileIcon($file['file_extension']) ?></div>
                        <div class="file-info">
                            <div class="name"><?= Ui::escape($file['original_name']) ?></div>
                            <?php if (empty($file['storage_available'])): ?>
                                <span class="badge-modern badge-warning file-availability"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Indisponible</span>
                            <?php endif; ?>
                            <div class="meta">
                                <span><?= FileManager::formatBytes($file['file_size']) ?></span>
                                <span>Non analysé par un antivirus</span>
                                <span class="file-meta-user"><?= Avatar::render($file['uploader_avatar_filename'] ?? null, (int)($file['user_id'] ?? 0), (string)($file['uploader_name'] ?? 'Inconnu'), 'avatar avatar-sm') ?> Par <?= Ui::escape($file['uploader_name'] ?? 'Inconnu') ?></span>
                                <span><?= Ui::formatDate($file['uploaded_at'], 'd/m/Y H:i') ?></span>
                            </div>
                        </div>
                        <div class="file-actions">
                            <?php if (!empty($file['storage_available'])): ?>
                            <a href="/telecharger?id=<?= $file['id'] ?>" class="btn-modern btn-outline-modern btn-sm" title="Télécharger"><i class="bi bi-download"></i></a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</main>

<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php require __DIR__ . '/includes/SiteFooter.php'; ?>
</body>
</html>

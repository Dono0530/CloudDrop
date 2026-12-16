<?php
/**
 * PREVIEW - Aperçu de fichiers (images, PDF, vidéo, audio, texte)
 * Les fichiers sont servis via PHP pour éviter les restrictions .htaccess
 */
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
Auth::requireLogin();

require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/FileStream.php';

$fm = new FileManager();
$fileId = (int)($_GET['id'] ?? 0);
$file = $fm->getFileById($fileId);

if (!$file || !$fm->canAccessFile(
    $file,
    Auth::isLoggedIn() ? (int)$_SESSION['user_id'] : null
)) {
    render_error_page(404);
}

$ext = strtolower($file['file_extension']);
$type = FileManager::getPreviewType($ext, (string)($file['mime_type'] ?? ''));

if ($type === 'none') { header('Location: /php/download_file.php?id=' . $fileId); exit; }

try {
    FileStream::plainSize($file, FileStream::resolvePath($file));
} catch (Throwable) {
    render_error_page(404);
}

// Servir le fichier via PHP (pas d'accès direct /uploads/)
$fileUrl = '/php/preview_serve.php?id=' . $fileId;
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <title>Aperçu - <?= Ui::escape($file['original_name']) ?></title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
    <style>
        .preview-container { max-width:100%; max-height:75vh; display:flex; align-items:center; justify-content:center; }
        .preview-container img { max-width:100%; max-height:70vh; border-radius:8px; object-fit:contain; }
        .preview-container video { max-width:100%; max-height:70vh; border-radius:8px; }
        .preview-container audio { width:100%; }
        .preview-container .pdf-frame { width:100%; height:75vh; border:none; border-radius:8px; }
        .preview-container pre { background:var(--light-2); color:var(--text); padding:1.5rem; border-radius:8px; max-height:70vh; overflow:auto; width:100%; font-size:0.85rem; line-height:1.6; text-align:left; }
        [data-theme="dark"] .preview-container pre { background:#0f172a; color:#f1f5f9; }
    </style>
</head>
<body>

<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>

<main class="container-fluid px-4 py-4 reader-page">
    <a class="reader-back" href="/php/download.php"><i class="bi bi-arrow-left"></i> Mes fichiers</a>
    <div class="page-header fade-in d-flex justify-content-between align-items-start">
        <div>
            <h1 style="font-size:1.3rem;"><?= FileManager::getFileIcon($ext) ?> <?= Ui::escape($file['original_name']) ?></h1>
            <p><?= FileManager::formatBytes($file['file_size']) ?> · Importé par <?= Ui::escape($file['uploader_name']) ?> · <?= Ui::formatDate($file['uploaded_at'], 'd/m/Y H:i') ?></p>
            <?php if (($file['risk_level'] ?? 'normal') === 'elevated'): ?><div class="file-risk-badge"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> Exécutable / Script / Archive</div><?php endif; ?>
            <p class="file-not-analyzed"><i class="bi bi-info-circle" aria-hidden="true"></i> Ce fichier n’a pas été analysé par un antivirus. Vérifiez-le avant de l’ouvrir.</p>
            <?php if (preg_match('/^[a-f0-9]{64}$/D', (string)($file['sha256'] ?? ''))): ?><p class="file-hash"><strong>SHA-256</strong> <code><?= Ui::escape((string)$file['sha256']) ?></code></p><?php endif; ?>
        </div>
        <a href="/php/download_file.php?id=<?= $file['id'] ?>" class="btn-modern btn-primary-modern"><i class="bi bi-download"></i> Télécharger</a>
    </div>

    <div class="card-modern fade-in fade-in-delay-1">
        <div class="card-body-modern">
            <div class="preview-container">
                <?php if ($type === 'image'): ?>
                    <img src="<?= $fileUrl ?>" alt="<?= Ui::escape($file['original_name']) ?>">

                <?php elseif ($type === 'video'): ?>
                    <video controls preload="metadata" src="<?= $fileUrl ?>">
                        Votre navigateur ne supporte pas la vidéo.
                    </video>

                <?php elseif ($type === 'audio'): ?>
                    <audio controls preload="metadata" src="<?= $fileUrl ?>">
                        Votre navigateur ne supporte pas l'audio.
                    </audio>

                <?php elseif ($type === 'pdf'): ?>
                    <iframe src="<?= $fileUrl ?>" class="pdf-frame"></iframe>

                <?php elseif ($type === 'text'): ?>
                    <pre id="textContent">Chargement...</pre>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php if ($type === 'text'): ?>
<script<?= Ui::cspNonceAttribute() ?>>
fetch('<?= $fileUrl ?>')
    .then(r => { if (!r.ok) throw new Error(); return r.text(); })
    .then(t => { document.getElementById('textContent').textContent = t; })
    .catch(() => { document.getElementById('textContent').textContent = 'Erreur de chargement du fichier.'; });
</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>


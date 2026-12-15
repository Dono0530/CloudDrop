<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/DownloadConfirmation.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    render_error_page(405);
}

$fm = new FileManager();
$shareToken = is_string($_GET['share'] ?? null) ? strtolower($_GET['share']) : '';
$fileId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$isShare = $shareToken !== '' && preg_match('/^[a-f0-9]{64}$/D', $shareToken);
if (($isShare && $fileId !== false) || (!$isShare && ($fileId === false || $fileId <= 0))) render_error_page(404);

$file = null;
$target = '';
$kind = '';
$resource = '';
if ($isShare) {
    if (SiteControl::settings()['block_elevated_share_links'] === '1') render_error_page(404);
    $share = $fm->getShareByToken($shareToken);
    if (!$share || (!empty($share['password_hash'])
        && (int)($_SESSION['share_link_access'][(int)$share['id']] ?? 0) <= time())) {
        header('Location: /php/share.php?token=' . rawurlencode($shareToken), true, 303);
        exit;
    }
    $file = $fm->getFileById((int)$share['file_id']);
    $kind = 'share';
    $resource = $shareToken;
    $target = '/php/actions.php?' . http_build_query(['share' => $shareToken]);
    if (Auth::isLoggedIn() && $file && (int)$file['user_id'] === (int)$_SESSION['user_id']) {
        header('Location: ' . $target, true, 303);
        exit;
    }
} else {
    Auth::requireLogin();
    $file = $fm->getFileById((int)$fileId);
    if (!$file || !$fm->canAccessFile($file, (int)$_SESSION['user_id'])) render_error_page(404);
    if ((int)$file['user_id'] === (int)$_SESSION['user_id']) {
        header('Location: /php/download_file.php?id=' . (int)$fileId, true, 303);
        exit;
    }
    $kind = 'file';
    $resource = (string)(int)$fileId;
    $target = '/php/download_file.php?id=' . (int)$fileId;
}

if (!$file || ($file['risk_level'] ?? 'normal') !== 'elevated') {
    header('Location: ' . $target, true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) render_error_page(403);
    $grant = DownloadConfirmation::issue($kind, $resource);
    $separator = str_contains($target, '?') ? '&' : '?';
    header('Location: ' . $target . $separator . 'confirm=' . rawurlencode($grant), true, 303);
    exit;
}
$formAction = $isShare
    ? '/php/confirm_download.php?share=' . rawurlencode($shareToken)
    : '/php/confirm_download.php?id=' . (int)$fileId;
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <title>Confirmation de téléchargement - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<main class="container py-5" style="max-width:760px;">
    <section class="card-modern">
        <div class="card-body-modern">
            <div class="file-risk-badge"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> Exécutable / Script / Archive</div>
            <h1 class="h3 mt-3">Confirmer le téléchargement</h1>
            <p><strong><?= Ui::escape((string)$file['original_name']) ?></strong></p>
            <p class="alert-modern alert-warning-modern">Ce fichier est signalé comme potentiellement actif et n'a pas été analysé. Ne l'ouvrez que si vous faites confiance à son auteur.</p>
            <form method="POST" action="<?= Ui::escape($formAction) ?>">
                <?= Auth::csrfField() ?>
                <button class="btn-modern btn-primary-modern" type="submit"><i class="bi bi-download" aria-hidden="true"></i> J’ai compris, télécharger</button>
                <a class="btn-modern btn-outline-modern" href="<?= $isShare ? '/php/share.php?token=' . rawurlencode($shareToken) : '/php/download.php' ?>">Annuler</a>
            </form>
        </div>
    </section>
</main>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>

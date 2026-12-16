<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';
require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/UploadPolicy.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');
$fm = new FileManager();
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
if (!preg_match('/^[a-f0-9]{64}$/i', $token)) render_error_page(404);

$share = $fm->getShareByToken($token);
$expired = !$share;
$unlockError = '';
if (!$share) $share = $fm->getShareByTokenForDisplay($token);
if (!$expired && $share && SiteControl::settings()['block_elevated_share_links'] === '1'
    && ($share['risk_level'] ?? 'normal') === 'elevated') render_error_page(404);

if (!$expired && !empty($share['password_hash']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') !== 'unlock_share'
        || !Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) {
        render_error_page(403);
    }
    $ipAddress = clouddrop_client_ip();
    $shareId = (int)$share['id'];
    $locks = DatabaseAdvisoryLock::acquire(['share-password:' . $shareId . ':' . $ipAddress]);
    if ($locks === null) {
        $unlockError = 'Trop de tentatives simultanées. Réessayez.';
    } else {
        $unlocked = false;
        try {
            if ($fm->isSharePasswordRateLimited($shareId, $ipAddress)) {
                $unlockError = 'Trop de tentatives. Réessayez dans 15 minutes.';
            } else {
                $providedPassword = is_string($_POST['share_password'] ?? null)
                    && strlen($_POST['share_password']) <= 128
                    ? $_POST['share_password'] : null;
                if ($providedPassword === null || !password_verify($providedPassword, $share['password_hash'])) {
                    $fm->recordFailedSharePasswordAttempt($shareId, $ipAddress);
                    $unlockError = 'Mot de passe incorrect.';
                } else {
                    $fm->clearSharePasswordAttempts($shareId, $ipAddress);
                    ShareAccess::grant($share);
                    $unlocked = true;
                }
            }
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
        if ($unlocked) {
            header('Location: /php/share.php?token=' . rawurlencode($token));
            exit;
        }
    }
}

$shareUnlocked = !$expired && ShareAccess::allowed($share);
$previewExtension = strtolower((string)($share['file_extension'] ?? ''));
$previewMime = !$expired ? UploadPolicy::previewMime($previewExtension, (string)($share['mime_type'] ?? '')) : null;
$canPreviewShare = !$expired && $previewMime !== null;
$previewUrl = '/php/share_preview.php?token=' . rawurlencode($token);
$previewIsImage = is_string($previewMime) && str_starts_with($previewMime, 'image/');
$previewIsVideo = is_string($previewMime) && str_starts_with($previewMime, 'video/');
$previewIsAudio = is_string($previewMime) && str_starts_with($previewMime, 'audio/');
$elevatedDownload = ($share['risk_level'] ?? 'normal') === 'elevated';
$shareDownloadUrl = $elevatedDownload
    ? '/php/confirm_download.php?share=' . rawurlencode($token)
    : '/php/actions.php?share=' . rawurlencode($token);
$downloadLimitReached = !$expired && $share['download_limit'] !== null
    && (int)$share['download_count'] >= (int)$share['download_limit'];
if ($shareUnlocked && !$downloadLimitReached) ShareAccess::markNoticeDisplayed($share);
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= Ui::themeBootstrap() ?>
    <title>Partage - CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
</head>
<body>
<?php require __DIR__ . '/../includes/SiteHeader.php'; ?>
<div class="share-page">
    <div class="share-card card-modern">
        <div class="card-body-modern">
            <div class="share-header">
                <span class="share-logo"><i class="bi bi-cloud-fill"></i></span>
                <h1>CloudDrop</h1>
            </div>

            <?php if ($expired || !$share): ?>
                <div class="share-expired">
                    <i class="bi bi-clock-history" style="font-size:3rem;color:var(--warning);"></i>
                    <h2>Lien expiré ou invalide</h2>
                    <p>Ce lien n'est plus disponible. Il a peut-être expiré ou le fichier a été supprimé.</p>
                </div>
            <?php elseif (!$shareUnlocked): ?>
                <div class="share-file-info">
                    <div class="share-file-icon"><i class="bi bi-lock-fill"></i></div>
                    <h2 class="share-filename">Lien protégé</h2>
                    <p>Entrez le mot de passe communiqué par la personne qui a partagé ce fichier.</p>
                </div>
                <?php if ($unlockError): ?><div class="alert-modern alert-danger-modern"><?= Ui::escape($unlockError) ?></div><?php endif; ?>
                <p class="collection-notice">Pour protéger ce lien, CloudDrop enregistre les échecs de mot de passe avec votre adresse IP pendant 24 heures avant purge. <a href="/legal.php?page=confidentialite">Confidentialité</a></p>
                <form method="POST" action="/php/share.php?token=<?= rawurlencode($token) ?>">
                    <?= Auth::csrfField() ?>
                    <input type="hidden" name="action" value="unlock_share">
                    <div class="form-group-modern mb-3">
                        <label for="sharePassword">Mot de passe</label>
                        <input type="password" id="sharePassword" name="share_password" class="form-control-modern" required maxlength="128" autocomplete="current-password">
                    </div>
                    <button type="submit" class="btn-modern btn-primary-modern btn-lg w-100">Accéder au partage</button>
                </form>
            <?php else: ?>
                <div class="share-file-info">
                    <div class="share-file-icon"><?= FileManager::getFileIcon($share['file_extension']) ?></div>
                    <h2 class="share-filename"><?= Ui::escape($share['original_name']) ?></h2>
                    <?php if (($share['risk_level'] ?? 'normal') === 'elevated'): ?>
                        <div class="file-risk-badge"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> Exécutable / Script / Archive</div>
                    <?php endif; ?>
                    <p class="file-not-analyzed"><i class="bi bi-info-circle" aria-hidden="true"></i> Ce fichier n’a pas été analysé par un antivirus. Vérifiez-le avec votre propre outil de sécurité avant de l’ouvrir.</p>
                    <div class="share-file-meta">
                        <span><i class="bi bi-hdd-fill"></i> <?= FileManager::formatBytes($share['file_size']) ?></span>
                        <span><i class="bi bi-person-fill"></i> Partagé par <strong><?= Ui::escape($share['owner_name']) ?></strong></span>
                    </div>
                </div>

                <?php if (!$downloadLimitReached): ?>
                    <p class="collection-notice">Si vous ouvrez l’aperçu ou téléchargez ce fichier, le propriétaire du lien pourra voir votre adresse IP, les informations de votre navigateur, la date et le type d’accès pendant 180 jours au maximum. <a href="/legal.php?page=confidentialite#partages">Pourquoi et comment exercer vos droits</a></p>
                <?php endif; ?>
                <div class="share-expiry-badge">
                    <i class="bi bi-hourglass-split"></i>
                    <span>Expire le <?= Ui::formatDate($share['expires_at'], 'd/m/Y à H:i') ?></span>
                    <span class="countdown" data-expires="<?= Ui::escape($share['expires_at']) ?>"></span>
                </div>

                <?php if ($downloadLimitReached): ?>
                    <div class="alert-modern alert-warning-modern">La limite de téléchargements est atteinte.</div>
                <?php else: ?>
                    <a href="<?= Ui::escape($shareDownloadUrl) ?>" class="btn-modern btn-primary-modern btn-lg w-100 share-download-btn" data-unscanned-download>
                        <i class="bi bi-download"></i> Télécharger le fichier
                    </a>
                    <?php if ($elevatedDownload): ?>
                        <form id="confirmSharedDownload" method="post" action="<?= Ui::escape($shareDownloadUrl) ?>" hidden>
                            <?= Auth::csrfField() ?>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if (!empty($share['download_limit'])): ?>
                    <p style="text-align:center;color:var(--text-muted);font-size:.85rem;margin-top:1rem;">
                        Téléchargements restants : <?= max(0, (int)$share['download_limit'] - (int)$share['download_count']) ?> / <?= (int)$share['download_limit'] ?>
                    </p>
                <?php endif; ?>

                <?php if ($canPreviewShare && !$downloadLimitReached): ?>
                    <details class="share-link-preview mt-3">
                        <summary><i class="bi bi-eye" aria-hidden="true"></i> Afficher l’aperçu</summary>
                        <div class="share-link-preview-content">
                            <template>
                                <?php if ($previewIsImage): ?>
                                    <img src="<?= $previewUrl ?>" alt="<?= Ui::escape($share['original_name']) ?>">
                                <?php elseif ($previewIsVideo): ?>
                                    <video controls preload="metadata"><source src="<?= $previewUrl ?>">Votre navigateur ne supporte pas la vidéo.</video>
                                <?php elseif ($previewIsAudio): ?>
                                    <audio controls preload="metadata" src="<?= $previewUrl ?>">Votre navigateur ne supporte pas l’audio.</audio>
                                <?php else: ?>
                                    <iframe title="Aperçu du fichier partagé" src="<?= $previewUrl ?>" loading="lazy" referrerpolicy="no-referrer"></iframe>
                                <?php endif; ?>
                            </template>
                        </div>
                    </details>
                <?php endif; ?>
            <?php endif; ?>

            <div class="share-footer">
                <p><a href="/legal.php#signalement">Signaler un contenu illicite</a></p>
                <p>Propulsé par <a href="/" style="color:var(--primary);text-decoration:none;font-weight:500;">CloudDrop</a></p>
            </div>
        </div>
    </div>
</div>

<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script<?= Ui::cspNonceAttribute() ?>>
document.querySelector('.share-link-preview')?.addEventListener('toggle', function () {
    const template = this.querySelector('template');
    if (this.open && template) template.replaceWith(template.content);
});
document.querySelectorAll('.countdown').forEach(function(el) {
    const expires = new Date(el.dataset.expires.replace(' ', 'T') + 'Z').getTime();
    function update() {
        const now = Date.now();
        const diff = expires - now;
        if (diff <= 0) {
            el.textContent = 'Expiré';
            el.classList.add('expired');
            return;
        }
        const days = Math.floor(diff / (1000 * 60 * 60 * 24));
        const hours = Math.floor((diff % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
        const minutes = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
        const seconds = Math.floor((diff % (1000 * 60)) / 1000);
        let text = 'Reste ';
        if (days > 0) text += days + 'j ';
        text += hours + 'h ' + minutes + 'm ' + seconds + 's';
        el.textContent = text;
        if (diff < 3600000) el.classList.add('urgent');
    }
    update();
    setInterval(update, 1000);
});
document.querySelector('[data-unscanned-download]')?.addEventListener('click', async function(event) {
    if (!window.CloudDropDialogs) return;
    event.preventDefault();
    const form = document.getElementById('confirmSharedDownload');
    const confirmed = await window.CloudDropDialogs.confirm(
        'CloudDrop ne vérifie pas les fichiers avec un antivirus. Téléchargez ce fichier uniquement si vous faites confiance à son expéditeur. Vérifiez-le avant de l’ouvrir.',
        {
            title: form ? 'Fichier potentiellement dangereux' : 'Confirmer le téléchargement',
            icon: 'bi bi-exclamation-triangle',
            tone: form ? 'danger' : 'default',
            confirmText: 'Télécharger',
            cancelText: 'Annuler'
        }
    );
    if (!confirmed) return;
    if (form) form.requestSubmit();
    else window.location.assign(this.href);
});
</script>
<?php require __DIR__ . '/../includes/SiteFooter.php'; ?>
</body>
</html>

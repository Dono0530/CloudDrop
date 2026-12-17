<?php
/**
 * Navigation commune CloudDrop.
 * Les liens visibles et leur état actif sont définis ici pour toutes les pages HTML.
 */
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Avatar.php';

$siteHeaderPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$siteHeaderActive = static function (string $key) use ($siteHeaderPath): string {
    $routes = [
        'home' => ['/','/index.php'],
        'dashboard' => ['/php/dashboard.php'],
        'upload' => ['/php/upload.php'],
        'files' => ['/php/download.php','/php/preview.php','/php/confirm_download.php'],
        'shares' => ['/php/shares.php'],
        'profile' => ['/php/profile.php'],
        'admin' => ['/admin/index.php'],
        'legal' => ['/legal.php'],
        'login' => ['/auth/login.php'],
        'register' => ['/auth/register.php'],
    ];
    return in_array($siteHeaderPath, $routes[$key] ?? [], true) ? ' active' : '';
};
$siteHeaderLoggedIn = Auth::isLoggedIn() && empty($_SESSION['needs_email_verification']);
$siteHeaderIsAdmin = $siteHeaderLoggedIn && Auth::isAdmin();
$siteHeaderUser = $siteHeaderLoggedIn ? Auth::getUser() : null;
?>
<nav data-style="<?= Ui::escape($siteHeaderUser['ui_style'] ?? 'graphite') ?>" class="navbar-drive<?= $siteHeaderLoggedIn ? ' workspace-nav' : '' ?>" aria-label="Navigation principale">
    <div class="container-fluid px-3 px-md-4 d-flex align-items-center gap-2">
        <a class="navbar-brand" href="/index.php"><i class="bi bi-cloud-fill" aria-hidden="true"></i> CloudDrop</a>
        <div class="site-nav-menu">
            <button type="button" class="site-nav-toggle" aria-label="Ouvrir le menu de navigation" aria-expanded="false" aria-controls="siteNavLinks">
                <i class="bi bi-list" aria-hidden="true"></i><span>Menu</span>
            </button>
            <div id="siteNavLinks" class="site-nav-links">
                <a href="/index.php" class="nav-link<?= $siteHeaderActive('home') ?>"><i class="bi bi-house" aria-hidden="true"></i> Accueil</a>
                <?php if ($siteHeaderLoggedIn): ?>
                    <a href="/php/dashboard.php" class="nav-link<?= $siteHeaderActive('dashboard') ?>"><i class="bi bi-speedometer2" aria-hidden="true"></i> Tableau de bord</a>
                    <a href="/php/download.php" class="nav-link<?= $siteHeaderActive('files') ?>"><i class="bi bi-folder2-open" aria-hidden="true"></i> Mes fichiers</a>
                    <a href="/php/shares.php" class="nav-link<?= $siteHeaderActive('shares') ?>"><i class="bi bi-link-45deg" aria-hidden="true"></i> Partages</a>
                    <a href="/php/upload.php" class="nav-link<?= $siteHeaderActive('upload') ?>"><i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Importer</a>
                    <?php if (isset($fm) && $fm instanceof FileManager):
                        $navUsed = $storageUsed ?? $fm->getUserStorageUsage((int)$_SESSION['user_id']);
                        $navQuota = $storageQuota ?? $fm->getUserStorageQuota((int)$_SESSION['user_id']);
                    ?>
                        <a class="nav-storage" href="/php/profile.php#storageTitle">
                            <span><i class="bi bi-hdd" aria-hidden="true"></i> Stockage</span>
                            <progress value="<?= min($navUsed, $navQuota) ?>" max="<?= $navQuota ?>" aria-label="Stockage utilisé"></progress>
                            <small><?= FileManager::formatBytes($navUsed) ?> sur <?= FileManager::formatBytes($navQuota) ?></small>
                        </a>
                    <?php endif; ?>
                    <a href="/php/profile.php" class="nav-link<?= $siteHeaderActive('profile') ?>"><span class="site-nav-avatar"><?= Avatar::render($siteHeaderUser['avatar_filename'] ?? null, (int)($siteHeaderUser['id'] ?? 0), (string)($siteHeaderUser['pseudo'] ?? $_SESSION['username']), 'avatar avatar-sm') ?></span> Profil</a>
                    <?php if ($siteHeaderIsAdmin): ?>
                        <a href="/admin/index.php" class="nav-link<?= $siteHeaderActive('admin') ?>"><i class="bi bi-shield-lock" aria-hidden="true"></i> Administration</a>
                    <?php endif; ?>
                    <form method="POST" action="/auth/logout.php" class="site-nav-logout">
                        <?= Auth::csrfField() ?>
                        <button type="submit" class="nav-link nav-link-cta"><i class="bi bi-box-arrow-right" aria-hidden="true"></i> Déconnexion</button>
                    </form>
                <?php else: ?>
                    <a href="/auth/login.php" class="nav-link nav-link-cta<?= $siteHeaderActive('login') ?>"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> Connexion</a>
                    <a href="/auth/register.php" class="btn-modern btn-outline-modern btn-sm<?= $siteHeaderActive('register') ?>"><i class="bi bi-person-plus" aria-hidden="true"></i> S'inscrire</a>
                <?php endif; ?>
                <button type="button" class="theme-toggle" title="Changer de thème" aria-label="Changer de thème"></button>
            </div>
        </div>
    </div>
</nav>

<?php
function render_error_page(int $statusCode): void {
    $pages = [
        400 => ['title' => 'Requête invalide', 'message' => 'La demande ne peut pas être traitée. Vérifiez le lien et réessayez.'],
        405 => ['title' => 'Méthode non autorisée', 'message' => 'Cette action doit être effectuée depuis le site. Revenez à la page précédente.'],
        401 => ['title' => 'Connexion requise', 'message' => 'Connectez-vous pour accéder à cette page.'],
        403 => ['title' => 'Accès refusé', 'message' => 'Votre compte ne dispose pas des droits nécessaires pour afficher cette page.'],
        404 => ['title' => 'Page introuvable', 'message' => 'Cette adresse n’existe pas ou le contenu n’est plus disponible.'],
        410 => ['title' => 'Lien indisponible', 'message' => 'Ce lien a expiré ou a atteint sa limite de téléchargements.'],
        429 => ['title' => 'Trop de tentatives', 'message' => 'L’accès est temporairement limité. Réessayez dans quelques minutes.'],
        500 => ['title' => 'Incident temporaire', 'message' => 'CloudDrop rencontre un problème. Réessayez un peu plus tard.'],
    ];
    if (!isset($pages[$statusCode])) $statusCode = 500;
    http_response_code($statusCode);
    $page = $pages[$statusCode];
    $showLogin = in_array($statusCode, [401, 403], true);
    ?>
    <!DOCTYPE html>
    <html lang="fr" data-theme="light">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <?= Ui::themeBootstrap() ?>
        <meta name="robots" content="noindex, nofollow">
        <title><?= $statusCode ?> · <?= Ui::escape($page['title']) ?> - CloudDrop</title>
        <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
        <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
        <link href="<?= Ui::asset('/css/modern.css') ?>" rel="stylesheet">
    </head>
    <body class="error-page">
        <?php require __DIR__ . '/SiteHeader.php'; ?>
        <main class="error-stage">
            <section class="error-sheet" aria-labelledby="errorTitle">
                <div class="error-art" aria-hidden="true">
                    <div class="error-folder"><i class="bi <?= $statusCode === 403 ? 'bi-lock-fill' : ($statusCode === 404 ? 'bi-search' : 'bi-exclamation-lg') ?>"></i></div>
                </div>
                <div class="error-copy">
                    <span class="error-code">Erreur <?= $statusCode ?></span>
                    <h1 id="errorTitle"><?= Ui::escape($page['title']) ?></h1>
                    <p><?= Ui::escape($page['message']) ?></p>
                    <div class="error-actions">
                        <?php if ($siteHeaderLoggedIn): ?>
                            <a class="btn-modern btn-primary-modern" href="/php/download.php"><i class="bi bi-folder2-open"></i> Mes fichiers</a>
                        <?php elseif ($showLogin): ?>
                            <a class="btn-modern btn-primary-modern" href="/auth/login.php"><i class="bi bi-box-arrow-in-right"></i> Se connecter</a>
                        <?php endif; ?>
                        <a class="btn-modern <?= $siteHeaderLoggedIn || $showLogin ? 'btn-outline-modern' : 'btn-primary-modern' ?>" href="/index.php"><i class="bi bi-house"></i> Retour à l’accueil</a>
                    </div>
                </div>
            </section>
        </main>
        <?php require __DIR__ . '/SiteFooter.php'; ?>
        <script src="<?= Ui::asset('/js/theme.js') ?>"></script>
    </body>
    </html>
    <?php
    exit;
}

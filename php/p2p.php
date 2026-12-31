<?php
declare(strict_types=1);
require_once __DIR__.'/../config/init.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex');
$settings = SiteControl::settings();
$enabled = $settings['uploads_disabled'] !== '1' && $settings['downloads_disabled'] !== '1';
$uid = (int)($_SESSION['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    if (!$enabled || !Auth::validateCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        http_response_code(403);
        exit;
    }
    session_write_close();
    $body = file_get_contents('php://input', false, null, 0, 12289);
    $input = json_decode($body, true, 4);
    if (strlen($body) > 12288 || !is_array($input)) {
        http_response_code(400);
        exit;
    }
    try {
        $result = (new PeerRooms(rtrim(TEMP_DIR, '/').'/p2p'))->request($input, $uid, time());
        http_response_code($result['error'] ?? 200);
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        error_log('CloudDrop P2P: '.$e->getMessage());
        http_response_code(503);
    }
    exit;
}
if ($uid) $fm = new FileManager();
$stun = getenv('CLOUDDROP_STUN');
if ($stun === false) $stun = 'stun:stun.cloudflare.com:3478';
?>
<!doctype html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Transfert direct · CloudDrop</title>
    <?= Ui::themeBootstrap() ?>
    <?php foreach (['/assets/vendor/bootstrap/bootstrap.min.css','/assets/vendor/bootstrap-icons/bootstrap-icons.min.css','/css/modern.css','/css/p2p.css'] as $css): ?>
        <link rel="stylesheet" href="<?= Ui::asset($css) ?>">
    <?php endforeach ?>
</head>
<body>
<?php require __DIR__.'/../includes/SiteHeader.php'; ?>
<main class="direct-page">
    <header class="direct-heading">
        <h1>Transfert direct</h1>
        <p>Envoyez un fichier de navigateur à navigateur, sans le stocker sur CloudDrop.</p>
    </header>
    <?php if (!$enabled): ?>
        <p role="alert">Les transferts sont temporairement désactivés.</p>
    <?php else: ?>
    <section id="transfer" data-csrf="<?= Ui::escape($_SESSION[CSRF_TOKEN_NAME]) ?>"
             data-stun="<?= Ui::escape($stun) ?>" data-member="<?= (int)($uid > 0) ?>">
        <div class="direct-panel">
            <div class="direct-summary">
                <strong><i class="bi bi-broadcast"></i> <span id="heading">Envoi de fichier</span></strong>
                <span><i class="bi bi-shield-lock"></i> WebRTC chiffré</span>
            </div>
            <div id="send" hidden>
                <label id="drop" for="file">
                    <input id="file" type="file" aria-label="Choisir un fichier">
                    <span class="direct-art" aria-hidden="true">
                        <i class="bi bi-image"></i><i class="bi bi-file-earmark-zip"></i><i class="bi bi-cloud-arrow-up"></i>
                    </span>
                    <strong id="pick">Déposez un fichier ici</strong>
                    <span id="browse">ou <b>parcourez vos fichiers</b></span>
                    <small>Réception au-delà de 256 Mio avec l’application Windows ou un navigateur compatible</small>
                </label>
                <div class="direct-options">
                    <span><i class="bi bi-clock"></i> 15 min</span>
                    <span><i class="bi bi-people"></i> 4 demandes max.</span>
                    <button id="create" class="btn-modern btn-primary-modern" disabled><i class="bi bi-link-45deg"></i> Créer le lien</button>
                </div>
                <p class="direct-note">Toute personne disposant du lien pourra recevoir le fichier.</p>
            </div>
            <div id="document" hidden>
                <i class="bi bi-file-earmark"></i>
                <div><strong id="filename"></strong><small id="filesize"></small></div>
            </div>
            <div id="invite" hidden>
                <div class="direct-label">
                    <label for="url">Lien de partage</label>
                    <span><i class="bi bi-clock"></i> <span id="remaining"></span></span>
                </div>
                <div class="direct-copy">
                    <input id="url" readonly>
                    <button id="copy" class="btn-modern btn-primary-modern"><i class="bi bi-copy"></i> <span>Copier</span></button>
                </div>
            </div>
            <div id="recipients" hidden>
                <div class="direct-label"><strong>Destinataires</strong><span id="count">0 / 4</span></div>
                <p id="waiting">En attente d’une première connexion…</p>
                <div id="peers"></div>
            </div>
            <p id="status" role="status"></p>
            <progress id="progress" hidden aria-label="Réception"></progress>
            <div class="direct-actions">
                <button id="join" hidden class="btn-modern btn-primary-modern">Rejoindre le transfert</button>
                <button id="accept" hidden class="btn-modern btn-primary-modern"><i class="bi bi-download"></i> Recevoir le fichier</button>
                <a id="save" hidden class="btn-modern btn-primary-modern">Enregistrer le fichier</a>
                <button id="relay" hidden class="btn-modern btn-outline-modern">Repartager</button>
                <button id="stop" hidden><i class="bi bi-stop-circle"></i> Arrêter</button>
                <a id="again" href="/p2p" hidden>Nouveau transfert</a>
                <a id="login" href="/connexion" hidden class="btn-modern btn-primary-modern">Se connecter pour envoyer</a>
            </div>
            <noscript>Activez JavaScript pour le transfert direct.</noscript>
        </div>
        <aside class="direct-help">
            <i class="bi bi-info-circle"></i>
            <div>
                <strong>Gardez cet onglet ouvert pendant le transfert.</strong>
                <p>Les participants peuvent voir leurs adresses IP respectives.<?php if ($stun): ?> Le serveur de découverte <?= Ui::escape($stun) ?> reçoit aussi votre IP.<?php endif ?></p>
            </div>
        </aside>
        <?php if ($uid): ?><p class="direct-fallback">Réseau bloqué ou fichier trop volumineux ? <a href="/upload">Importer sur CloudDrop <i class="bi bi-arrow-up-right"></i></a></p><?php endif ?>
    </section>
    <script defer src="<?= Ui::asset('/js/p2p.js') ?>"></script>
    <?php endif ?>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php require __DIR__.'/../includes/SiteFooter.php'; ?>
</body>
</html>

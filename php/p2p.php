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
    <?php foreach (['/assets/vendor/bootstrap/bootstrap.min.css','/assets/vendor/bootstrap-icons/bootstrap-icons.min.css','/css/modern.css'] as $css): ?>
        <link rel="stylesheet" href="<?= Ui::asset($css) ?>">
    <?php endforeach ?>
</head>
<body>
<?php require __DIR__.'/../includes/SiteHeader.php'; ?>
<main class="container py-4" style="max-width:760px">
    <div class="page-header">
        <h1>Transfert direct</h1>
        <p>Le fichier passe d’un navigateur à l’autre par une connexion WebRTC chiffrée. CloudDrop ne le stocke pas.</p>
    </div>
    <?php if (!$enabled): ?>
        <p role="alert">Les transferts sont temporairement désactivés.</p>
    <?php else: ?>
    <section class="border rounded-4 p-4" id="transfer" data-csrf="<?= Ui::escape($_SESSION[CSRF_TOKEN_NAME]) ?>"
             data-stun="<?= Ui::escape($stun) ?>" data-member="<?= (int)($uid > 0) ?>">
        <p>Gardez cet onglet ouvert. Chaque participant peut voir l’adresse IP de l’autre.
            <?php if ($stun): ?>Le serveur de découverte <?= Ui::escape($stun) ?> reçoit aussi votre IP.<?php endif ?>
            Certains réseaux bloquent les connexions directes.</p>
        <div id="send" hidden>
            <label for="file" class="fw-bold">Choisir un fichier de 256 Mio maximum</label>
            <input id="file" type="file" class="form-control my-3">
            <p>Toute personne ayant le lien peut recevoir le fichier. Le lien accepte quatre demandes pendant 15 minutes.</p>
            <button id="create" class="btn-modern btn-primary-modern">Créer un lien temporaire</button>
        </div>
        <div id="invite" hidden>
            <label for="url">Lien à communiquer aux destinataires</label>
            <div class="input-group my-2">
                <input id="url" readonly class="form-control">
                <button id="copy" class="btn btn-outline-primary">Copier</button>
            </div>
        </div>
        <div id="peers"></div>
        <button id="join" hidden class="btn-modern btn-primary-modern">Rejoindre le transfert</button>
        <p id="status" role="status" class="mt-3 text-break"></p>
        <button id="accept" hidden class="btn-modern btn-primary-modern">Recevoir le fichier</button>
        <progress id="progress" hidden class="w-100" aria-label="Réception"></progress>
        <a id="save" hidden class="btn-modern btn-primary-modern">Enregistrer le fichier</a>
        <button id="relay" hidden class="btn-modern btn-outline-modern">Repartager</button>
        <button id="stop" hidden class="btn-modern btn-outline-modern">Arrêter</button>
        <a id="again" href="/p2p" hidden>Nouveau transfert</a>
        <a id="login" href="/connexion" hidden>Se connecter pour envoyer un fichier</a>
        <?php if ($uid): ?><p class="mt-4 mb-0">Connexion impossible ou fichier trop volumineux ? <a href="/upload">Importer sur CloudDrop</a></p><?php endif ?>
        <noscript>Activez JavaScript pour le transfert direct.</noscript>
    </section>
    <script defer src="<?= Ui::asset('/js/p2p.js') ?>"></script>
    <?php endif ?>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php require __DIR__.'/../includes/SiteFooter.php'; ?>
</body>
</html>

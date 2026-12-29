<?php
declare(strict_types=1);
require_once __DIR__.'/../config/init.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
if (isset($_GET['challenge'])) {
    $port=filter_var($_GET['port']??0,FILTER_VALIDATE_INT);
    $challenge=$_GET['challenge'];
    if (!$port || $port<1024 || $port>65535 || !is_string($challenge) || !preg_match('/^[a-f0-9]{64}$/D',$challenge)) {
        http_response_code(400); exit;
    }
    $_SESSION['desktop_link']=[$port,$challenge,time()+600];
    header('Location: /php/desktop_login.php'); exit;
}
[$port,$challenge,$expiry]=$_SESSION['desktop_link']??[0,'',0];
if ($expiry<time()) {unset($_SESSION['desktop_link']); http_response_code(410); exit('Relancez la connexion depuis CloudDrop Windows.');}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME]??null) || !hash_equals($challenge,$_POST['challenge']??'')) {http_response_code(403);exit;}
    unset($_SESSION['desktop_link']);
    if (isset($_POST['cancel'])) {header('Location: /');exit;}
    Auth::requireLogin();
    $code=bin2hex(random_bytes(32));
    $dir=rtrim(TEMP_DIR,'/').'/desktop-auth';
    if (!is_dir($dir) && !mkdir($dir,0700) && !is_dir($dir)) {http_response_code(503);exit;}
    foreach (glob($dir.'/*.grant') as $old) if (filemtime($old)<time()-90) @unlink($old);
    $grant=[$_SESSION['user_id'],$_SESSION['session_version'],$challenge,time()+90];
    if (!file_put_contents($dir.'/'.hash('sha256',$code).'.grant',json_encode($grant),LOCK_EX)) {http_response_code(503);exit;}
    $callback="http://127.0.0.1:$port/$challenge/$code";
}
$pageTitle='CloudDrop pour Windows';
?>
<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Associer CloudDrop pour Windows</title><?= Ui::themeBootstrap() ?>
<?php foreach (['/assets/vendor/bootstrap/bootstrap.min.css','/assets/vendor/bootstrap-icons/bootstrap-icons.min.css','/css/modern.css'] as $css): ?>
<link rel="stylesheet" href="<?= Ui::asset($css) ?>"><?php endforeach; ?></head><body>
<?php require __DIR__.'/../includes/SiteHeader.php';
?>
<main class="container py-5" style="max-width:560px">
<h1>CloudDrop pour Windows</h1>
<?php if (isset($callback)): ?>
<p>Retour à l’application…</p>
<a class="btn-modern btn-primary-modern" href="<?= $callback ?>">Ouvrir CloudDrop</a>
<script nonce="<?= CSP_NONCE ?>">location.replace(<?= json_encode($callback) ?>)</script>
<?php else: ?>
<?php if (!Auth::isLoggedIn()): ?>
<p>Identifiez-vous pour associer cet ordinateur.</p>
<a class="btn-modern btn-primary-modern" href="/connexion">Se connecter</a>
<a class="btn-modern btn-outline-modern" href="/inscription">Créer un compte</a>
<?php else: ?>
<p>Autoriser CloudDrop sur ce PC à consulter, modifier, partager et synchroniser les fichiers du compte <strong><?= htmlspecialchars($_SESSION['username']) ?></strong> ?</p>
<p>Continuez uniquement si vous venez de lancer la connexion sur ce PC.</p>
<?php endif; ?>
<form method="post" class="mt-3"><?= Auth::csrfField() ?>
<input type="hidden" name="challenge" value="<?= $challenge ?>">
<?php if (Auth::isLoggedIn()): ?><button class="btn-modern btn-primary-modern">Autoriser ce PC</button><?php endif; ?>
<button class="btn-modern btn-outline-modern" name="cancel">Annuler</button></form>
<?php endif; ?></main>
<?php require __DIR__.'/../includes/SiteFooter.php'; ?></body></html>

<?php
declare(strict_types=1);
require_once __DIR__.'/../config/init.php';
Auth::requireLogin();
header('Cache-Control: private, no-store');
$uid = (int)$_SESSION['user_id'];
$version = (int)$_SESSION['session_version'];
$db = Database::getInstance();
$scopes = ['upload'=>'Envoi seul', 'download'=>'Lecture et téléchargement', 'both'=>'Envoi et téléchargement'];
$secret = null;
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) render_error_page(403);
    if (isset($_POST['revoke'])) {
        $db->execute('DELETE FROM api_keys WHERE id=? AND user_id=?', [(int)$_POST['revoke'], $uid]);
        header('Location: /profil/api', true, 303);
        exit;
    }
    $label = trim((string)($_POST['label'] ?? ''));
    $scope = (string)($_POST['scope'] ?? '');
    $days = (int)($_POST['days'] ?? 0);
    if ($label === '' || mb_strlen($label)>60 || !isset($scopes[$scope]) || !in_array($days,[7,30,90,365],true)) {
        $error = 'Vérifiez le nom, les droits et la durée.';
    } else {
        $secret = 'cd_'.bin2hex(random_bytes(32));
        $db->execute("INSERT INTO api_keys(user_id,session_version,label,digest,scope,expires_at)
            VALUES(?,?,?,?,?,NOW()+INTERVAL $days DAY)", [$uid,$version,$label,hash('sha256',$secret),$scope]);
    }
}
$keys = $db->fetchAll('SELECT id,label,scope,expires_at,last_used FROM api_keys WHERE user_id=? AND session_version=? AND expires_at>NOW() ORDER BY id DESC', [$uid,$version]);
?>
<!doctype html>
<html lang="fr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Clés API · CloudDrop</title>
<?= Ui::themeBootstrap() ?>
<?php foreach (['/assets/vendor/bootstrap/bootstrap.min.css','/assets/vendor/bootstrap-icons/bootstrap-icons.min.css','/css/modern.css'] as $css): ?>
<link rel="stylesheet" href="<?= Ui::asset($css) ?>">
<?php endforeach ?>
</head><body>
<?php require __DIR__.'/../includes/SiteHeader.php'; ?>
<main class="container py-5"><div class="col-lg-10 mx-auto">
<a href="/profil">← Mon profil</a>
<h1 class="mt-3">Clés API</h1>
<p>Créez une clé par application. Limitez ses droits et conservez-la dans un gestionnaire de secrets. Ne la collez pas dans une conversation avec une IA.</p>
<?php if ($error): ?><p role="alert"><?= Ui::escape($error) ?></p><?php endif ?>
<?php if ($secret): ?>
<section class="alert alert-success"><strong>Copiez cette clé maintenant. Elle ne sera plus affichée.</strong>
<input class="form-control my-2" aria-label="Nouvelle clé" readonly value="<?= Ui::escape($secret) ?>">
<a href="/profil/api">J’ai enregistré ma clé</a></section>
<?php endif ?>
<form method="post" class="card-modern p-4 mb-4">
<?= Auth::csrfField() ?>
<div class="row g-3 align-items-end">
<label class="col-md-4">Application<input name="label" required maxlength="60" placeholder="Ex. Sauvegarde" class="form-control"></label>
<label class="col-md-4">Droits<select name="scope" class="form-select">
<?php foreach ($scopes as $s=>$title): ?><option value="<?= $s ?>"><?= $title ?></option><?php endforeach ?>
</select></label>
<label class="col-md-2">Durée<select name="days" class="form-select">
<option>7</option><option selected>30</option><option>90</option><option>365</option></select> jours</label>
<div class="col-md-2"><button class="btn-modern btn-primary-modern">Créer</button></div></div></form>
<h2 class="h4">Clés actives (<?= count($keys) ?>)</h2>
<?php foreach ($keys as $k): ?>
<form method="post" class="card-modern p-3 mb-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
<?= Auth::csrfField() ?>
<div class="text-break"><strong><?= Ui::escape($k['label']) ?></strong> · <?= $scopes[$k['scope']] ?><br>
<small>Expiration le <?= $k['expires_at'] ?> · Dernière utilisation <?= $k['last_used'] ?? '—' ?></small></div>
<button class="btn btn-outline-danger" name="revoke" value="<?= (int)$k['id'] ?>">Révoquer</button></form>
<?php endforeach ?>
<section class="card-modern p-4 mt-4">
<h2 class="h4">Utiliser l’API avec curl</h2>
<p>Placez la clé dans la variable d’environnement CLOUDDROP_KEY. La lecture concerne uniquement vos propres fichiers. Les envois arrivent à la racine.</p>
<pre><code>URL=https://clouddrop.dono0530.online/api/v1/files
AUTH="Authorization: Bearer $CLOUDDROP_KEY"
# Lister 100 fichiers (page suivante avec ?offset=100)
curl -fsS -H "$AUTH" "$URL"
# Télécharger le fichier 42
curl -fsS -H "$AUTH" "$URL?id=42" -o fichier.txt
# Envoyer un fichier de 1 octet à 8 Mio
T=$(openssl rand -hex 16)
curl -fsS -H "$AUTH" -H "X-Transfer-Id: $T" -H "X-File-Name: fichier.txt" \
  -H "Content-Type: application/octet-stream" --data-binary @fichier.txt "$URL"
# Répéter jusqu’à complete=true, puis lire response.fileId
curl -fsS -H "$AUTH" "$URL?transfer=$T"</code></pre>
<p>Encodez le nom en UTF-8 puis en pourcentage. Au-delà de 8 Mio, envoyez des blocs de 8 Mio sauf le dernier, avec le même identifiant et nom, X-File-Size (total en octets) et X-Chunk-Index (à partir de 0). Arrêtez en cas d’état failed ou cancelled.</p>
</section></div></main></body></html>

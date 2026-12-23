<?php
declare(strict_types=1);
require_once __DIR__.'/../config/init.php';
Auth::requireLogin();
$fm = new FileManager();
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
$examples = [
    ['Configurer votre application', 'Dans le gestionnaire de secrets de votre outil, enregistrez la clé sous CLOUDDROP_KEY. Pour une IA, configurez le connecteur sans coller la clé dans la conversation. Dans Bash, exécutez ces deux lignes avant les exemples suivants.', <<<'CMD'
URL='https://clouddrop.dono0530.online/api/v1/files'
AUTH="Authorization: Bearer ${CLOUDDROP_KEY:?Définissez CLOUDDROP_KEY}"
CMD],
    ['Envoyer un fichier', 'Avec le droit d’envoi, placez rapport.pdf dans le dossier courant. Cet exemple accepte un fichier de 1 octet à 8 Mio. Gardez le même terminal ouvert pour suivre le transfert.', <<<'CMD'
T=$(openssl rand -hex 16)
curl --fail-with-body -H "$AUTH" \
  -H "X-Transfer-Id: $T" -H "X-File-Name: rapport.pdf" \
  -H "Content-Type: application/octet-stream" \
  --data-binary @rapport.pdf "$URL"
CMD],
    ['Suivre un envoi', 'Le serveur traite le fichier après réception. Relancez cette commande avec la même clé jusqu’à ce que complete soit vrai. Le champ response.fileId contient alors le numéro du fichier. Si l’état est failed ou cancelled, le transfert a échoué ou a été annulé.', 'curl --fail-with-body -H "$AUTH" "$URL?transfer=$T"'],
    ['Lister mes fichiers', 'Avec le droit de téléchargement, récupérez les noms, tailles et identifiants de vos fichiers. Chaque page contient jusqu’à 100 résultats. Ajoutez ?offset=100 à l’adresse pour lire la page suivante.', 'curl --fail-with-body -H "$AUTH" "$URL"'],
    ['Télécharger un fichier', 'Remplacez 42 par le numéro obtenu dans la liste. Choisissez un nom de destination qui n’existe pas encore.', 'curl -fS -H "$AUTH" "$URL?id=42" -o copie.pdf'],
];
function keyDate(?string $date): string {
    return $date ? date('d/m/Y à H:i', strtotime($date)) : 'Jamais';
}
?>
<!doctype html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Clés API - CloudDrop</title>
    <?= Ui::themeBootstrap() ?>
    <?php foreach (['/assets/vendor/bootstrap/bootstrap.min.css','/assets/vendor/bootstrap-icons/bootstrap-icons.min.css','/css/modern.css','/css/keys.css'] as $css): ?>
        <link rel="stylesheet" href="<?= Ui::asset($css) ?>">
    <?php endforeach ?>
</head>
<body>
<?php require __DIR__.'/../includes/SiteHeader.php'; ?>
<main class="container-fluid px-3 px-sm-4 py-4 profile-page api-page">
    <div class="page-header profile-page-heading">
        <div>
            <span class="profile-kicker"><i class="bi bi-person-vcard"></i> Espace personnel</span>
            <h1>Clés API</h1>
            <p>Autorisez un script, une application ou un assistant IA à transférer des fichiers avec CloudDrop.</p>
        </div>
        <a href="/profil" class="btn-modern btn-outline-modern"><i class="bi bi-arrow-left"></i> Mon profil</a>
    </div>
    <?php if ($error): ?><p role="alert" class="alert alert-danger"><?= Ui::escape($error) ?></p><?php endif ?>
    <?php if ($secret): ?>
    <section class="card-modern profile-section card-body-modern api-secret">
        <h2><i class="bi bi-check-circle"></i> Clé créée pour <?= Ui::escape($label) ?></h2>
        <p>Enregistrez cette clé dans un gestionnaire de secrets. Elle ne sera plus visible après avoir quitté la page.</p>
        <div class="profile-field-row">
            <input id="secret" class="form-control-modern" aria-label="Clé à conserver" readonly value="<?= Ui::escape($secret) ?>">
            <button type="button" class="btn-modern btn-primary-modern" data-copy="secret">Copier la clé</button>
            <a class="btn-modern btn-outline-modern" href="/profil/api">Terminé</a>
        </div>
    </section>
    <?php endif ?>
    <div class="row gx-4 profile-layout">
        <div class="col-lg-5">
            <section class="card-modern profile-section">
                <h2 class="card-header-modern"><span><i class="bi bi-key"></i> Nouvelle clé</span></h2>
                <form method="post" class="card-body-modern profile-form">
                    <?= Auth::csrfField() ?>
                    <div class="form-group-modern">
                        <label for="label">Nom de l’application</label>
                        <input id="label" name="label" required maxlength="60" class="form-control-modern" placeholder="Ex. Sauvegarde du NAS">
                        <small>Créez une clé par application pour pouvoir couper chaque accès séparément.</small>
                    </div>
                    <fieldset>
                        <legend>Accès autorisé</legend>
                        <?php foreach ([
                            'upload'=>['Envoi uniquement','Ajoute des fichiers à la racine de votre espace.'],
                            'download'=>['Téléchargement uniquement','Liste et télécharge tous les fichiers dont vous êtes propriétaire.'],
                            'both'=>['Envoi et téléchargement','Réunit les deux droits, sans autoriser la suppression.']
                        ] as $value=>[$title,$hint]): ?>
                        <label class="api-option">
                            <input type="radio" name="scope" value="<?= $value ?>" <?= $value==='upload'?'checked':'' ?>>
                            <span><?= $title ?><small><?= $hint ?></small></span>
                        </label>
                        <?php endforeach ?>
                    </fieldset>
                    <div class="form-group-modern mt-3">
                        <label for="days">Durée de validité</label>
                        <select name="days" id="days" class="form-control-modern">
                            <?php foreach ([7,30,90,365] as $duration): ?>
                            <option value="<?= $duration ?>" <?= $duration===30?'selected':'' ?>><?= $duration ?> jours</option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <button class="btn-modern btn-primary-modern w-100"><i class="bi bi-plus-lg"></i> Créer la clé</button>
                </form>
            </section>
        </div>
        <div class="col-lg-7">
            <section class="card-modern profile-section">
                <h2 class="card-header-modern"><span><i class="bi bi-shield-check"></i> Clés actives</span><span class="api-count"><?= count($keys) ?></span></h2>
                <?php if (!$keys): ?>
                <div class="card-body-modern text-center py-4">
                    <i class="bi bi-key api-symbol" aria-hidden="true"></i>
                    <h3>Aucune clé active</h3>
                    <p class="mb-0">Vos clés apparaîtront ici avec leur date d’expiration et leur dernière utilisation.</p>
                </div>
                <?php endif ?>
                <?php foreach ($keys as $k): ?>
                <article class="card-body-modern api-row">
                    <div>
                        <h3><?= Ui::escape($k['label']) ?></h3>
                        <small><?= $scopes[$k['scope']] ?> · Expire le <?= keyDate($k['expires_at']) ?></small>
                        <small>Dernière utilisation · <?= keyDate($k['last_used']) ?></small>
                    </div>
                    <form method="post" data-revoke>
                        <?= Auth::csrfField() ?>
                        <button class="btn-modern btn-outline-modern" name="revoke" value="<?= (int)$k['id'] ?>">Révoquer</button>
                    </form>
                </article>
                <?php endforeach ?>
            </section>
            <section class="card-modern profile-section">
                <h2 class="card-header-modern"><span><i class="bi bi-terminal"></i> Guide d’intégration</span><span class="profile-section-hint">Bash · curl</span></h2>
                <?php foreach ($examples as $i=>[$title,$description,$command]): ?>
                <details <?= $i===0?'open':'' ?>>
                    <summary><?= $title ?><i class="bi bi-chevron-down"></i></summary>
                    <div>
                        <p><?= $description ?></p>
                        <pre><code id="cmd<?= $i ?>"><?= Ui::escape($command) ?></code></pre>
                        <button type="button" class="btn-modern btn-outline-modern" data-copy="cmd<?= $i ?>"><i class="bi bi-clipboard"></i> Copier</button>
                    </div>
                </details>
                <?php endforeach ?>
                <details>
                    <summary>Envoyer plus de 8 Mio<i class="bi bi-chevron-down"></i></summary>
                    <div>Découpez le fichier en blocs de 8 Mio (8 388 608 octets). Seul le dernier peut être plus petit. Envoyez chaque bloc avec la même clé, le même identifiant de transfert et le même nom de fichier encodé pour une URL. Ajoutez à chaque requête <code>X-File-Size</code> (taille totale en octets) et <code>X-Chunk-Index</code> (numéro du bloc, à partir de 0).</div>
                </details>
                <details>
                    <summary>Résoudre une erreur d’accès<i class="bi bi-chevron-down"></i></summary>
                    <div><p><strong>401 · Clé refusée</strong><br>Vérifiez que la clé figure dans les clés actives et que votre outil envoie bien l’en-tête Authorization avec le préfixe Bearer.</p>
                    <strong>403 · Accès refusé</strong><br>Vérifiez les droits de la clé. Si Cloudflare indique le code 1010, essayez les commandes curl ci-dessus.</div>
                </details>
            </section>
        </div>
    </div>
</main>
<script src="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/keys.js') ?>" defer></script>
<?php require __DIR__.'/../includes/SiteFooter.php'; ?>
</body>
</html>

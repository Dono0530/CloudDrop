<?php
declare(strict_types=1);
require_once __DIR__.'/../config/init.php';
Auth::requireLogin();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$fm = new FileManager();
$manager = new SyncManager(Database::getInstance(), (int)$_SESSION['user_id'], (int)$_SESSION['session_version']);
$sharing=new SyncInvitations(Database::getInstance(),(int)$_SESSION['user_id']);
$secret = $error = null;
if (isset($_GET['suggest'])) {
    header('Content-Type: application/json');
    echo json_encode($sharing->suggestions((string)$_GET['suggest']));
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? null)) render_error_page(403);
    try {
        if (isset($_POST['operation'])) $sharing->change($_POST);
        else $secret = $manager->change($_POST);
        if (!$secret) {
            header('Location: /synchronisation', true, 303);
            exit;
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (PDOException $e) {
        $error = ($e->errorInfo[1] ?? null) === 1062 ? 'Ce nom est déjà utilisé.' : 'Enregistrement impossible. Réessayez.';
    }
}
$devices = $manager->devices();
$groups = $manager->groups();
$available = array_filter($devices, fn($device) => $device['valid']);
$choices = static function (array $selected = []) use ($available): void { ?>
    <fieldset class="sync-choices">
        <legend>Appareils du groupe</legend>
        <?php foreach ($available as $device): ?>
            <label class="api-option">
                <input type="checkbox" name="devices[]" value="<?= (int)$device['id'] ?>" <?= isset($selected[$device['id']])?'checked':'' ?>>
                <?= Ui::escape($device['name']) ?>
            </label>
        <?php endforeach ?>
    </fieldset>
<?php }; ?>
<!doctype html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Synchronisation · CloudDrop</title>
    <?= Ui::themeBootstrap() ?>
    <?php foreach (['/assets/vendor/bootstrap/bootstrap.min.css','/assets/vendor/bootstrap-icons/bootstrap-icons.min.css','/css/modern.css','/css/keys.css','/css/sync.css'] as $css): ?>
        <link rel="stylesheet" href="<?= Ui::asset($css) ?>">
    <?php endforeach ?>
</head>
<body>
<?php require __DIR__.'/../includes/SiteHeader.php'; ?>
<main class="container-fluid px-3 px-sm-4 py-4 profile-page api-page sync-page">
    <div class="page-header profile-page-heading">
        <div>
            <span class="profile-kicker"><i class="bi bi-arrow-repeat"></i> Espace personnel</span>
            <h1>Synchronisation</h1>
            <p>Les PC hors ligne récupèrent leurs modifications à la prochaine connexion.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a class="btn-modern btn-primary-modern" href="/php/windows.php" download="CloudDrop-Setup.exe">
                <i class="bi bi-windows" aria-hidden="true"></i> Télécharger pour Windows
            </a>
            <a class="btn-modern btn-outline-modern" href="/synchronisation"><i class="bi bi-arrow-clockwise"></i> Actualiser</a>
        </div>
    </div>
    <?php if ($error): ?><p role="alert" class="alert alert-danger"><?= Ui::escape($error) ?></p><?php endif ?>
    <section class="card-modern card-body-modern mb-4">
        <h2>Partage entre comptes</h2>
        <form method="post" class="d-flex flex-wrap gap-2">
            <?= Auth::csrfField() ?>
            <select class="form-select w-auto" aria-label="Groupe" name="id" required>
                <?php foreach ($groups as $g): if ($g['file_name']!==null) continue; ?>
                <option value="<?= (int)$g['id'] ?>"><?= Ui::escape($g['name']) ?></option>
                <?php endforeach ?>
            </select>
            <input class="form-control-modern w-auto" name="target" autocomplete="off" list="sync-people" placeholder="Pseudo ou e-mail" required><datalist id="sync-people"></datalist>
            <select class="form-select w-auto" name="permission" aria-label="Droits"><option value="read">Lecture seule</option><option value="write">Lecture et écriture</option></select>
            <button class="btn-modern btn-primary-modern" name="operation" value="invite">Inviter</button>
        </form>
        <?php foreach ($sharing->visible() as $invite): ?>
        <form method="post" class="d-flex align-items-center gap-2 flex-wrap mt-3">
            <?= Auth::csrfField() ?>
            <input type="hidden" name="id" value="<?= (int)$invite['id'] ?>">
            <input type="hidden" name="guest_id" value="<?= (int)$invite['guest_id'] ?>">
            <strong><?= Ui::escape($invite['name']) ?></strong>
            <?= Ui::escape($invite['mine']?$invite['guest']:$invite['owner']) ?>
            · <?= ['accepted'=>'Acceptée','declined'=>'Refusée','pending'=>'En attente'][$invite['status']] ?>
            · <?= $invite['permission']==='write'?'Lecture et écriture':'Lecture seule' ?>
            <?php if ($invite['mine']): ?>
                <input type="hidden" name="permission" value="<?= $invite['permission']==='write'?'read':'write' ?>">
                <button class="btn-modern btn-outline-modern" name="operation" value="rights"><?= $invite['permission']==='write'?'Limiter à la lecture':'Autoriser l’écriture' ?></button>
                <button class="btn-modern btn-outline-modern" name="operation" value="revoke">Révoquer</button>
            <?php elseif ($invite['status']==='pending'): ?>
                <button class="btn-modern btn-primary-modern" name="operation" value="accept">Accepter</button>
                <button class="btn-modern btn-outline-modern" name="operation" value="decline">Refuser</button>
            <?php else: ?>
                <select class="form-select w-auto" aria-label="PC" name="device" required>
                <?php foreach ($available as $pc): ?><option value="<?= (int)$pc['id'] ?>"><?= Ui::escape($pc['name']) ?></option><?php endforeach ?>
                </select>
                <button class="btn-modern btn-outline-modern" name="operation" value="attach">Associer le PC</button>
                Choisissez le dossier local dans l’application Windows.
            <?php endif ?>
        </form>
        <?php endforeach ?>
    </section>
    <?php if ($secret): ?>
    <section class="card-modern profile-section card-body-modern api-secret">
        <h2><i class="bi bi-key"></i> Clé de <?= Ui::escape($_POST['name']) ?></h2>
        <p>Enregistrez-la maintenant dans le fichier <code>device.key</code> de ce PC, hors du dossier partagé. Elle ne sera plus affichée.</p>
        <div class="profile-field-row">
            <input id="secret" class="form-control-modern" type="password" aria-label="Clé de l’appareil" readonly autocomplete="off" value="<?= Ui::escape($secret) ?>">
            <button type="button" class="btn-modern btn-primary-modern" data-copy="secret">Copier la clé</button>
            <a class="btn-modern btn-outline-modern" href="/synchronisation">Terminé</a>
        </div>
    </section>
    <?php endif ?>
    <div class="row gx-4 profile-layout">
        <div class="col-lg-7 sync-left">
            <section class="card-modern profile-section">
                <h2 class="card-header-modern"><span><i class="bi bi-folder2-open"></i> Fichiers et dossiers</span><span class="api-count"><?= count($groups) ?></span></h2>
                <?php if (!$groups): ?>
                <div class="card-body-modern sync-empty">
                    <i class="bi bi-folder-plus api-symbol"></i>
                    <h3>Aucun dossier synchronisé</h3>
                    <p>Associez vos PC, puis créez un groupe par dossier ou par fichier. Les modifications et les suppressions se propagent dans les deux sens.</p>
                </div>
                <?php endif ?>
                <?php foreach ($groups as $g): $id=(int)$g['id']; ?>
                <article class="sync-group">
                    <div class="sync-line">
                        <i class="bi <?= $g['file_name']?'bi-file-earmark':'bi-folder2' ?> api-symbol"></i>
                        <div><h3><?= Ui::escape($g['name']) ?></h3>
                        <small>Groupe n°<?= $id ?> · <?= $g['file_name'] !== null ? Ui::escape($g['file_name']) : (int)$g['files'].((int)$g['files']>1?' fichiers':' fichier') ?></small></div>
                    </div>
                    <?php if (!$g['members']): ?><p>Ajoutez un PC à ce groupe.</p><?php endif ?>
                    <?php foreach ($devices as $device):
                        $member = $g['members'][$device['id']] ?? null;
                        if (!$member) continue;
                        $pending = (int)$member['pending'];
                        [$state,$label,$icon] = match (true) {
                            !$device['valid'] => ['error','Clé expirée','exclamation-circle'],
                            $member['last_error'] !== null => ['error','Erreur','exclamation-circle'],
                            $pending > 0 => ['wait',"$pending en attente",'clock'],
                            !$member['last_sync'] => ['wait','En attente','clock'],
                            default => ['ok','Synchronisé','check-circle'],
                        }; ?>
                        <div class="sync-line sync-delivery">
                            <div><strong><?= Ui::escape($device['name']) ?></strong>
                            <small><?= $member['last_error'] ? 'Vérifiez le journal de l’agent.' : ($member['last_sync'] ? 'Dernier cycle le '.Ui::formatDate($member['last_sync']) : 'Premier cycle en attente') ?></small></div>
                            <span class="sync-state <?= $state ?>"><i class="bi bi-<?= $icon ?>"></i> <?= Ui::escape($label) ?></span>
                        </div>
                    <?php endforeach ?>
                    <details>
                        <summary>Gérer le groupe <i class="bi bi-chevron-down"></i></summary>
                        <div>
                            <?php if ($available): ?>
                            <form method="post">
                                <?= Auth::csrfField() ?><input type="hidden" name="id" value="<?= $id ?>">
                                <?php $choices($g['members']); ?>
                                <button name="action" value="members" class="btn-modern btn-primary-modern">Enregistrer</button>
                            </form>
                            <?php endif ?>
                            <form method="post" class="mt-3" data-confirm="Chaque PC du groupe recevra à nouveau la liste des fichiers et des suppressions. Les fichiers identiques ne seront pas téléchargés.">
                                <?= Auth::csrfField() ?><input type="hidden" name="id" value="<?= $id ?>">
                                <button class="btn-modern btn-outline-modern" name="action" value="refresh">Remettre en file</button>
                            </form>
                            <form method="post" class="mt-3" data-confirm="Supprimer le groupe, ses blocs et les transferts en attente du serveur ? Les fichiers locaux seront conservés." data-confirm-tone="danger">
                                <?= Auth::csrfField() ?><input type="hidden" name="id" value="<?= $id ?>">
                                <button class="sync-danger" name="action" value="delete">Supprimer le groupe</button>
                            </form>
                        </div>
                    </details>
                </article>
                <?php endforeach ?>
                <?php if ($available): ?>
                <details class="sync-new" <?= !$groups?'open':'' ?>>
                    <summary><span><i class="bi bi-plus-lg"></i> Nouveau groupe</span><i class="bi bi-chevron-down"></i></summary>
                    <div>
                        <form method="post" class="profile-form">
                            <?= Auth::csrfField() ?>
                            <label>Nom du groupe<input required maxlength="80" name="name" class="form-control-modern" placeholder="Ex. Projets"></label>
                            <label>Fichier unique (facultatif)<input maxlength="80" name="file" class="form-control-modern" placeholder="Ex. planning.xlsx"></label>
                            <small>Laissez vide pour synchroniser le dossier entier et ses sous-dossiers. Les suppressions sont aussi synchronisées.</small>
                            <?php $choices(); ?>
                            <button class="btn-modern btn-primary-modern" name="action" value="group">Créer le groupe</button>
                        </form>
                    </div>
                </details>
                <?php endif ?>
            </section>
            <?php if ($groups && $available): ?>
            <section class="card-modern profile-section">
                <h2 class="card-header-modern"><span><i class="bi bi-gear"></i> Configurer l’agent</span></h2>
                <div class="card-body-modern profile-form" id="sync-config">
                    <small>Les chemins saisis restent dans votre navigateur. Créez les dossiers sur le PC avant de lancer l’agent.</small>
                    <label>Appareil<select id="sync-pc" class="form-control-modern">
                        <?php foreach ($available as $d): ?><option value="<?= (int)$d['id'] ?>"><?= Ui::escape($d['name']) ?></option><?php endforeach ?>
                    </select></label>
                    <label>Dossier privé de l’agent<input class="form-control-modern" id="sync-home" placeholder="C:\Users\Moi\CloudDrop"></label>
                    <small>Placez-y <code>device.key</code> et le fichier de configuration. Gardez-le hors des dossiers synchronisés.</small>
                    <?php foreach ($groups as $g): ?>
                    <label data-devices="<?= implode(',', array_map('intval',array_keys($g['members']))) ?>" hidden>
                        <?= Ui::escape($g['name']) ?> · <?= $g['file_name'] !== null ? 'dossier contenant '.Ui::escape($g['file_name']) : 'dossier local' ?>
                        <input data-group="<?= (int)$g['id'] ?>" class="form-control-modern" placeholder="D:\Projets">
                    </label>
                    <?php endforeach ?>
                    <p id="sync-hint" role="status"></p>
                    <button id="sync-export" class="btn-modern btn-outline-modern" type="button"><i class="bi bi-download"></i> Télécharger config.json</button>
                    <small>Depuis ce dossier, lancez <code>agent --config config.json once</code> puis <code>agent --config config.json run</code> pour la surveillance continue.</small>
                </div>
            </section>
            <?php endif ?>
        </div>
        <div class="col-lg-5 sync-right">
            <section class="card-modern profile-section">
                <h2 class="card-header-modern"><span><i class="bi bi-pc-display"></i> Mes appareils</span><span class="api-count"><?= count($devices) ?></span></h2>
                <?php foreach ($devices as $device): ?>
                <article class="sync-line sync-device">
                    <i class="bi bi-laptop api-symbol"></i>
                    <div><h3><?= Ui::escape($device['name']) ?></h3>
                        <small><?= !$device['valid'] ? 'Clé expirée' : ($device['online'] ? 'Vu récemment' : ($device['last_seen'] ? 'Hors ligne · '.Ui::formatDate($device['last_seen']) : 'Jamais connecté')) ?></small>
                    </div>
                    <form method="post" data-confirm="Ce PC perdra l’accès à tous les groupes. Ses copies locales resteront disponibles." data-confirm-tone="danger">
                        <?= Auth::csrfField() ?><input type="hidden" name="id" value="<?= (int)$device['id'] ?>">
                        <button class="sync-danger" name="action" value="revoke">Révoquer</button>
                    </form>
                </article>
                <?php endforeach ?>
                <form method="post" class="card-body-modern profile-form">
                    <?= Auth::csrfField() ?>
                    <label>Nom du PC<input required class="form-control-modern" name="name" maxlength="80" placeholder="Ex. Portable de travail"></label>
                    <button class="btn-modern btn-primary-modern" name="action" value="device"><i class="bi bi-plus-lg"></i> Associer un PC</button>
                    <small>Utilisez une clé différente pour chaque appareil.</small>
                </form>
            </section>
        </div>
    </div>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<script src="<?= Ui::asset('/js/keys.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/sync.js') ?>" defer></script>
<?php require __DIR__.'/../includes/SiteFooter.php'; ?>
</body>
</html>

<?php
require_once __DIR__ . '/config/init.php';
require_once __DIR__ . '/includes/LegalPages.php';

$document = $_GET['page'] ?? 'mentions';
if (!is_string($document) || !isset(LegalPages::DOCUMENTS[$document])) {
    render_error_page(404);
}
[$title, $icon, $summary] = LegalPages::DOCUMENTS[$document];
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= Ui::themeBootstrap() ?>
    <?php if (!isset($_GET['page'])): ?>
    <script<?= Ui::cspNonceAttribute() ?>>if (location.hash === '#credits') location.replace('/legal.php?page=credits');</script>
    <?php endif; ?>
    <meta name="description" content="<?= Ui::escape($summary) ?>">
    <title><?= Ui::escape($title) ?> · CloudDrop</title>
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/modern.css') ?>">
    <link rel="stylesheet" href="<?= Ui::asset('/css/legal.css') ?>">
</head>
<body>
<?php require __DIR__ . '/includes/SiteHeader.php'; ?>
<main class="legal-layout">
    <aside class="legal-sidebar">
        <nav aria-label="Informations légales">
            <?php foreach (LegalPages::DOCUMENTS as $key => [$label, $symbol]): ?>
            <a href="<?= LegalPages::url($key) ?>" <?= $key === $document ? 'aria-current="page"' : '' ?>>
                <i class="bi bi-<?= $symbol ?>" aria-hidden="true"></i>
                <?php if (isset(LegalPages::SHORT_LABELS[$key])): ?>
                    <span class="d-none d-md-inline"><?= Ui::escape($label) ?></span>
                    <span class="d-md-none"><?= LegalPages::SHORT_LABELS[$key] ?></span>
                <?php else: ?>
                    <?= Ui::escape($label) ?>
                <?php endif; ?>
            </a>
            <?php endforeach; ?>
        </nav>
        <a class="legal-contact" href="mailto:contact@dono0530.online">
            <i class="bi bi-envelope" aria-hidden="true"></i>contact@dono0530.online
        </a>
    </aside>
    <article class="legal-paper">
        <header>
            <div class="legal-meta"><i class="bi bi-<?= $icon ?>" aria-hidden="true"></i>
                <span>Mis à jour le <time datetime="2026-12-16">16 décembre 2026</time></span>
            </div>
            <h1><?= Ui::escape($title) ?></h1>
            <p><?= Ui::escape($summary) ?></p>
        </header>
        <?php if ($document === 'mentions'): ?>
        <section>
            <h2>Éditeur et hébergement</h2>
            <p>CloudDrop est un projet personnel, sans société déclarée. Son éditeur non professionnel assure la publication du site et héberge les fichiers sur son propre serveur.</p>
            <p>Le site est accessible à l’adresse <a href="https://clouddrop.dono0530.online">clouddrop.dono0530.online</a>. Les connexions passent par le réseau de Cloudflare, qui achemine les requêtes vers le serveur.</p>
        </section>
        <section>
            <h2>Contacter l’éditeur</h2>
            <p>Pour toute question sur le service ou vos données, écrivez à <a href="mailto:contact@dono0530.online">contact@dono0530.online</a>.</p>
            <h3>Signaler un contenu ou un abus</h3>
            <p>Indiquez le lien concerné, la date du constat et ce qui vous semble problématique. Ne joignez pas le fichier suspect et ne communiquez jamais votre mot de passe.</p>
            <a class="legal-action" href="mailto:contact@dono0530.online?subject=Signalement%20CloudDrop">Signaler un abus <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        </section>
        <?php elseif ($document === 'cgu'): ?>
        <section>
            <h2>Votre compte et vos fichiers</h2>
            <p>CloudDrop vous permet de stocker, classer et partager des fichiers dans la limite de votre espace disponible. Gardez vos identifiants confidentiels et déconnectez-vous sur les appareils partagés.</p>
            <p>Vous devez disposer des droits nécessaires pour déposer et diffuser vos fichiers. Les contenus illicites, malveillants ou portant atteinte aux droits d’autrui sont interdits.</p>
        </section>
        <section>
            <h2>Qui peut accéder à vos contenus ?</h2>
            <p>Vos fichiers et dossiers sont privés par défaut. Vous choisissez ensuite comment les partager.</p>
            <ul>
                <li><strong>Par dossier.</strong> Accordez à un compte CloudDrop un accès en lecture ou en écriture. Vérifiez le destinataire et les droits accordés.</li>
                <li><strong>Par lien.</strong> Toute personne qui reçoit le lien, même transféré, peut accéder au fichier sous réserve du mot de passe éventuel. Le lien cesse de fonctionner à son expiration ou à sa révocation. Vous pouvez aussi limiter les téléchargements.</li>
            </ul>
            <p>Révoquer un accès ne supprime pas les copies déjà téléchargées.</p>
        </section>
        <section>
            <h2>Avant de télécharger</h2>
            <p class="legal-note"><i class="bi bi-shield-exclamation" aria-hidden="true"></i><span>CloudDrop n’analyse pas les fichiers avec un antivirus. Vérifiez la provenance du fichier et analysez-le avec vos propres outils avant de l’ouvrir ou de le partager.</span></p>
            <p>Lors d’un aperçu ou d’un téléchargement par lien, le propriétaire peut consulter votre adresse IP et la date d’accès. <a href="?page=confidentialite">Consulter la politique de confidentialité</a>.</p>
        </section>
        <section>
            <h2>Disponibilité et suspension</h2>
            <p>Le service est fourni en l’état. Des interruptions ou des pertes de données peuvent survenir. Conservez une copie indépendante de vos fichiers importants.</p>
            <p>L’éditeur peut suspendre un compte ou restreindre l’accès à un contenu en cas d’abus, de risque pour la sécurité ou d’obligation légale. Pour demander un réexamen, <a href="mailto:contact@dono0530.online">contactez l’éditeur</a>.</p>
        </section>
        <?php elseif ($document === 'confidentialite'): ?>
        <section>
            <h2>Pourquoi ces données sont-elles utilisées ?</h2>
            <p>L’éditeur de CloudDrop est responsable du traitement. Il utilise les données nécessaires à la fourniture du service demandé et poursuit un intérêt légitime de sécurisation du service et de prévention des abus.</p>
            <h3>Gérer votre compte</h3>
            <p>CloudDrop utilise votre pseudonyme, l’empreinte de votre mot de passe si vous en avez un et votre éventuelle photo de profil. Si vous choisissez la connexion Google, CloudDrop reçoit notamment un identifiant Google, votre adresse e-mail et son état de vérification.</p>
            <h3>Stocker et partager vos fichiers</h3>
            <p>Le service traite le contenu, le nom, la taille, le type et l’emplacement des fichiers, ainsi que les droits d’accès et les paramètres des liens. Les destinataires ont accès aux contenus que vous leur partagez.</p>
            <h3>Suivre les accès et prévenir les abus</h3>
            <p>CloudDrop journalise des actions, leur date et l’adresse IP. Pour les aperçus et téléchargements par lien, il enregistre aussi les informations de navigateur. Le propriétaire du lien peut consulter l’historique des accès, y compris les adresses IP.</p>
        </section>
        <section>
            <h2>Durées de conservation</h2>
            <dl class="legal-durations">
                <dt>Compte et fichiers</dt><dd>Jusqu’à leur suppression, sous réserve des sauvegardes et obligations applicables.</dd>
                <dt>Activité et accès aux liens</dt><dd>180 jours avant purge.</dd>
                <dt>Tentatives de connexion et de mot de passe de partage</dt><dd>24 heures avant purge.</dd>
            </dl>
        </section>
        <section>
            <h2>Services externes</h2>
            <p>Cloudflare traite des données de connexion pour transmettre le trafic et, lorsque Turnstile est activé, vérifier que les demandes ne sont pas automatisées. Google intervient si vous choisissez de vous connecter avec ce service.</p>
            <p>Consultez les politiques de <a href="https://www.cloudflare.com/privacypolicy/" rel="noreferrer">Cloudflare</a> et de <a href="https://policies.google.com/privacy?hl=fr" rel="noreferrer">Google</a>, ainsi que les informations sur les <a href="?page=cookies">cookies et le stockage local</a>.</p>
        </section>
        <section>
            <h2>Exercer vos droits</h2>
            <p>Selon votre situation, vous pouvez demander l’accès à vos données, leur rectification, leur effacement, leur portabilité ou la limitation du traitement, et vous opposer à certains usages.</p>
            <p>Écrivez à <a href="mailto:contact@dono0530.online">contact@dono0530.online</a> en précisant votre demande et le compte concerné. Une vérification d’identité peut être nécessaire en cas de doute. Vous pouvez également <a rel="noreferrer" href="https://cnil.fr/fr/adresser-une-plainte">adresser une plainte à la CNIL</a>.</p>
        </section>
        <?php elseif ($document === 'cookies'): ?>
        <section>
            <h2>Session et sécurité</h2>
            <p>Un cookie de session permet à CloudDrop de reconnaître votre session d’une page à l’autre et de protéger vos actions. Le bloquer peut empêcher la connexion ou l’accès à un partage protégé.</p>
            <p>CloudDrop ne configure pas de cookies publicitaires. Les services de sécurité de Cloudflare peuvent utiliser des mécanismes de vérification sur votre appareil.</p>
        </section>
        <section>
            <h2>Stockage local du navigateur</h2>
            <h3>Préférences d’affichage</h3>
            <p>Le navigateur mémorise le mode clair ou sombre et vos préférences de présentation pour les prochaines visites, jusqu’à leur modification ou leur effacement.</p>
            <h3>Reprise des envois</h3>
            <p>Pour retrouver un envoi interrompu, CloudDrop peut conserver localement son identifiant, le nom, la taille et la date de modification du fichier, le dossier et des informations sur le découpage. Ces données de reprise ne contiennent pas le fichier lui-même. Les entrées expirées sont écartées à la prochaine lecture.</p>
        </section>
        <section>
            <h2>Effacer ces données</h2>
            <p>Dans les paramètres de confidentialité de votre navigateur, ouvrez les données des sites, recherchez <strong>clouddrop.dono0530.online</strong> puis supprimez ses données.</p>
            <p>Cette opération peut vous déconnecter, réinitialiser vos préférences et empêcher la reprise d’un envoi. Elle ne supprime ni votre compte ni vos fichiers déjà enregistrés sur le serveur.</p>
        </section>
        <?php else: ?>
        <section>
            <h2>CloudDrop</h2>
            <p>CloudDrop est un projet personnel de stockage et de partage de fichiers auto-hébergé. Son code source est hébergé sur GitHub.</p>
            <a class="legal-action" href="https://github.com/Dono0530/CloudDrop" rel="noreferrer"><i class="bi bi-github" aria-hidden="true"></i> Dépôt CloudDrop <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        </section>
        <section>
            <h2>Interface et icônes</h2>
            <p>Ces deux bibliothèques sont servies directement depuis CloudDrop.</p>
            <a class="legal-resource" href="https://getbootstrap.com/" rel="noreferrer"><i class="bi bi-bootstrap" aria-hidden="true"></i> Bootstrap <span>Composants de l’interface</span><i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
            <a class="legal-resource" href="https://icons.getbootstrap.com/" rel="noreferrer"><i class="bi bi-grid" aria-hidden="true"></i> Bootstrap Icons <span>Bibliothèque d’icônes</span><i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        </section>
        <?php endif; ?>
    </article>
</main>
<script src="<?= Ui::asset('/js/theme.js') ?>"></script>
<?php require __DIR__ . '/includes/SiteFooter.php'; ?>
</body>
</html>

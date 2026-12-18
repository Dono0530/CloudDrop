<?php
require_once __DIR__ . '/config/init.php';
require_once __DIR__ . '/includes/LegalPages.php';

$document = $_GET['page'] ?? 'mentions';
if (!is_string($document) || !isset(LegalPages::DOCUMENTS[$document])) {
    render_error_page(404);
}
[$title, $icon, $summary] = LegalPages::DOCUMENTS[$document];
$supportEmail = Ui::escape(Mailer::enabled() ? MAIL_ADDRESS : 'contact@dono0530.online');
?>
<!DOCTYPE html>
<html lang="fr" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= Ui::themeBootstrap() ?>
    <?php if (!isset($_GET['page'])): ?>
    <script<?= Ui::cspNonceAttribute() ?>>if (location.hash === '#credits') location.replace('/informations?page=credits');</script>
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
        <a class="legal-contact" href="mailto:<?= $supportEmail ?>">
            <i class="bi bi-envelope" aria-hidden="true"></i><?= $supportEmail ?>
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
            <p>CloudDrop est un service gratuit ouvert au public, sans publicité ni revenus, exploité à titre personnel par un particulier. L’éditeur assure lui-même la direction de la publication, l’hébergement du site et le stockage des fichiers sur son serveur en France.</p>
            <p>Le site est accessible à l’adresse <a href="https://clouddrop.dono0530.online">clouddrop.dono0530.online</a>. Les connexions passent par le réseau de Cloudflare, qui achemine les requêtes vers le serveur.</p>
        </section>
        <section>
            <h2>Contacter l’éditeur</h2>
            <p>Pour toute question sur le service ou vos données, écrivez à <a href="mailto:<?= $supportEmail ?>"><?= $supportEmail ?></a>.</p>
            <h3 id="signalement">Signaler un contenu ou un abus</h3>
            <p>Tout visiteur peut écrire à l’éditeur sans créer de compte. Pour faciliter l’examen d’un signalement, précisez dans votre message :</p>
            <ul>
                <li>l’adresse exacte du contenu et la date du constat,</li>
                <li>les faits et les raisons pour lesquelles vous pensez que ce contenu est illicite ou contraire aux <a href="?page=cgu">conditions d’utilisation</a>,</li>
                <li>votre nom et votre adresse électronique, sauf pour un signalement d’abus sexuels sur mineurs où ces informations sont facultatives,</li>
                <li>une déclaration indiquant que vous estimez de bonne foi les informations fournies exactes et complètes.</li>
            </ul>
            <p>Ne joignez pas le contenu suspect et ne transmettez aucun mot de passe. L’éditeur examine les signalements et répond par e-mail pour accuser réception et communiquer sa décision et les recours possibles, lorsque des coordonnées sont disponibles. Vous pouvez demander un réexamen à la même adresse.</p>
            <a class="legal-action" href="mailto:<?= $supportEmail ?>?subject=Signalement%20CloudDrop">Signaler un abus <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
        </section>
        <?php elseif ($document === 'cgu'): ?>
        <section>
            <h2>Votre compte et vos fichiers</h2>
            <p>CloudDrop est gratuit et ouvert au public. Ces conditions s’appliquent aux titulaires de compte et aux visiteurs de liens de partage. Vous pouvez cesser d’utiliser le service et supprimer votre compte depuis votre profil. En cas de difficulté, contactez l’éditeur.</p>
            <p>CloudDrop vous permet de stocker, classer et partager des fichiers dans la limite de votre espace disponible. Gardez vos identifiants confidentiels et déconnectez-vous sur les appareils partagés.</p>
            <p>Vous conservez vos droits sur vos contenus. Vous autorisez CloudDrop à les stocker, à en produire les aperçus et à les transmettre dans la mesure nécessaire au service que vous demandez. Vous devez disposer des droits nécessaires pour déposer et diffuser vos fichiers. Les contenus illicites, malveillants ou portant atteinte aux droits d’autrui sont interdits.</p>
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
            <p>Lors d’un aperçu ou d’un téléchargement par lien, le propriétaire peut consulter votre adresse IP, les informations de votre navigateur, la date et le type d’accès. <a href="?page=confidentialite">Consulter la politique de confidentialité</a>.</p>
        </section>
        <section>
            <h2>Disponibilité et suspension</h2>
            <p>Le service est fourni en l’état. Des interruptions ou des pertes de données peuvent survenir. L’éditeur ne réalise aucune sauvegarde des fichiers ni de la base de données. Conservez une copie indépendante de vos fichiers importants. Ces précisions ne limitent pas les responsabilités prévues par les dispositions impératives du droit applicable.</p>
            <p>L’éditeur peut suspendre un compte ou restreindre l’accès à un contenu en cas d’abus, de risque pour la sécurité ou d’obligation légale. L’éditeur examine les signalements au cas par cas. Il peut retirer un fichier ou révoquer un lien. Sauf interdiction légale, il indique à la personne concernée les motifs, la portée et la durée de la mesure lorsque ses coordonnées sont disponibles. Pour demander un réexamen, <a href="mailto:<?= $supportEmail ?>">contactez l’éditeur</a>.</p>
            <p><a href="/informations#signalement">Signaler un contenu illicite</a>. Les conditions sont soumises au droit français, sous réserve des protections impératives applicables. Vous conservez le droit de saisir les juridictions compétentes.</p>
        </section>
        <?php elseif ($document === 'confidentialite'): ?>
        <section>
            <h2>Pourquoi ces données sont-elles utilisées ?</h2>
            <p>Le particulier qui édite et héberge CloudDrop en France est responsable du traitement. Vous pouvez lui écrire à <a href="mailto:<?= $supportEmail ?>"><?= $supportEmail ?></a>. Les données viennent de vous, de votre navigateur, des utilisateurs qui vous partagent un contenu et, si vous le choisissez, de Google.</p>
            <h3>Gérer votre compte</h3>
            <p>Pour exécuter le contrat de service, CloudDrop utilise votre pseudonyme, l’empreinte de votre mot de passe si vous en avez un et votre éventuelle photo de profil. Si vous choisissez la connexion Google, CloudDrop reçoit notamment un identifiant Google, votre adresse e-mail et son état de vérification. Le nom et la photo Google peuvent être utilisés pour initialiser votre profil. La photo est facultative. Si vous renseignez une adresse e-mail de sécurité, CloudDrop l’utilise pour confirmer votre adresse, envoyer les liens de récupération et les notifications de sécurité. Les liens de récupération expirent après 30 minutes et les liens de vérification après 24 heures. Les tentatives d’envoi sont conservées un jour pour limiter les abus. Les messages sont traités par le serveur de messagerie Stalwart de l’éditeur. Sans identifiants locaux ou connexion Google, vous ne pouvez pas accéder à un compte.</p>
            <h3>Stocker et partager vos fichiers</h3>
            <p>Pour exécuter vos demandes de stockage et de partage dans le cadre du contrat, le service traite le contenu, le nom, la taille, le type et l’emplacement des fichiers, ainsi que les droits d’accès et les paramètres des liens. Ces informations sont nécessaires au fonctionnement des fichiers et des liens. Les destinataires voient les contenus partagés et le pseudonyme du propriétaire. Ne déposez des données de tiers que si vous y êtes autorisé.</p>
            <h3 id="partages">Suivre les accès et prévenir les abus</h3>
            <p>Pour protéger les comptes et détecter les accès abusifs, CloudDrop s’appuie sur son intérêt légitime et celui des propriétaires à sécuriser leurs partages. Les journaux contiennent l’action, sa date, l’adresse IP et, selon l’action, le compte, le fichier ou le dossier concerné.</p>
            <p class="legal-note">Si vous lancez un aperçu ou un téléchargement par lien, le propriétaire peut consulter les 20 derniers accès, avec l’adresse IP complète, les informations envoyées par le navigateur, la date et le type d’accès. Vous pouvez renoncer à ouvrir le fichier ou demander un autre mode de transmission à l’expéditeur.</p>
            <p>Les contrôles automatiques peuvent temporairement limiter les tentatives de connexion ou bloquer une requête suspecte. Vous pouvez contacter l’éditeur pour demander un examen humain.</p>
            <p>Les administrateurs habilités accèdent aux informations nécessaires à l’exploitation et à la sécurité. L’éditeur traite les messages et signalements pour répondre aux demandes et prévenir les abus, sur le fondement de son intérêt légitime ou d’une obligation légale. Il peut communiquer les données requises aux autorités compétentes lorsqu’il y est tenu.</p>
        </section>
        <section>
            <h2>Durées de conservation</h2>
            <dl class="legal-durations">
                <dt>Compte et fichiers</dt><dd>Le compte est conservé jusqu’à sa suppression. Le contenu d’un fichier est retiré à sa suppression. Certaines métadonnées, notamment son nom, sa taille et la date de suppression, peuvent subsister jusqu’à la suppression du compte. Aucune sauvegarde de la base ou des fichiers n’est réalisée.</dd>
                <dt>Transferts interrompus</dt><dd>Nettoyage des fragments inactifs après 10 minutes.</dd>
                <dt>Activité et accès aux liens</dt><dd>180 jours, puis purge au prochain passage horaire.</dd>
                <dt>Journaux web du serveur</dt><dd>Rotation hebdomadaire avec quatre archives, en plus du journal en cours.</dd>
                <dt>Demandes et signalements</dt><dd>Le temps du traitement et, en cas de litige ou d’obligation légale, pour la durée nécessaire à la défense des droits ou imposée par la loi.</dd>
                <dt>Tentatives de connexion et de mot de passe de partage</dt><dd>24 heures, puis purge au prochain passage horaire.</dd>
            </dl>
        </section>
        <section>
            <h2>Services externes</h2>
            <p>Cloudflare achemine les requêtes vers le serveur français. Son outil Turnstile vérifie les demandes de connexion et d’inscription pour limiter les abus. Il traite notamment l’adresse IP et des signaux du navigateur pour le compte de l’éditeur, et pour son propre compte lorsqu’il améliore la détection des robots. <a href="https://developers.cloudflare.com/turnstile/reference/turnstile-privacy-addendum/" rel="noreferrer">Détails sur Turnstile</a>.</p>
            <p>Si vous choisissez Google, ce fournisseur reçoit notamment des données de connexion et l’identification de l’application. Ces services peuvent traiter des données hors de l’Espace économique européen, notamment aux États-Unis. Selon le destinataire et le traitement, les garanties annoncées comprennent les décisions d’adéquation, dont le cadre UE–États-Unis pour les organismes certifiés, ou les clauses contractuelles types. Vous pouvez consulter les <a href="https://www.cloudflare.com/cloudflare-customer-dpa/" rel="noreferrer">garanties de Cloudflare</a> et les <a href="https://policies.google.com/privacy/frameworks?hl=fr" rel="noreferrer">garanties de Google</a> ou en demander une copie à l’éditeur.</p>
            <p>Consultez les politiques de <a href="https://www.cloudflare.com/privacypolicy/" rel="noreferrer">Cloudflare</a> et de <a href="https://policies.google.com/privacy?hl=fr" rel="noreferrer">Google</a>, ainsi que les informations sur les <a href="?page=cookies">cookies et le stockage local</a>.</p>
        </section>
        <section>
            <h2>Exercer vos droits</h2>
            <p>Selon votre situation, vous pouvez demander l’accès à vos données, leur rectification, leur effacement, leur portabilité ou la limitation du traitement, et vous opposer, pour des raisons tenant à votre situation particulière, aux traitements fondés sur l’intérêt légitime. Vous pouvez définir des directives sur le sort de vos données après votre décès.</p>
            <p>Écrivez à <a href="mailto:<?= $supportEmail ?>"><?= $supportEmail ?></a> en précisant votre demande et le compte concerné. Une vérification d’identité peut être nécessaire en cas de doute. Une réponse vous sera apportée dans un délai d’un mois. Ce délai peut être prolongé de deux mois en raison du nombre ou de la complexité des demandes. Le motif du report vous sera alors indiqué dans le premier mois. Vous pouvez également <a rel="noreferrer" href="https://cnil.fr/fr/adresser-une-plainte">adresser une plainte à la CNIL</a>.</p>
        </section>
        <?php elseif ($document === 'cookies'): ?>
        <section>
            <h2>Session et sécurité</h2>
            <p>Un cookie de session permet à CloudDrop de reconnaître votre session d’une page à l’autre et de protéger vos actions. Après connexion, le cookie reste valable pendant <?= (int)SESSION_LIFETIME / 86400 ?> jours d’inactivité, même après la fermeture du navigateur. Déconnectez-vous pour mettre fin à la session sur cet appareil. Le bloquer peut empêcher la connexion ou l’accès à un partage protégé.</p>
            <p>CloudDrop ne configure pas de cookies publicitaires ni de mesure d’audience. Le cookie de session est nécessaire à la sécurité et au service demandé. Les services de sécurité de Cloudflare peuvent utiliser des mécanismes de vérification sur votre appareil.</p>
        </section>
        <section>
            <h2>Stockage local du navigateur</h2>
            <h3>Préférences d’affichage</h3>
            <p>Le navigateur mémorise le mode clair ou sombre (<code>theme</code>) et la disposition choisie (<code>cloud-layout</code>) pour les prochaines visites, jusqu’à leur modification ou leur effacement.</p>
            <h3>Reprise des envois</h3>
            <p>Pour retrouver un envoi interrompu, CloudDrop peut conserver localement son identifiant, le nom, la taille et la date de modification du fichier, le dossier et des informations sur le découpage. Ces données de reprise ne contiennent pas le fichier lui-même. Ces entrées, associées à votre compte dans ce navigateur, expirent après <?= (int)UPLOAD_RESUME_TTL / 60 ?> minutes sans mise à jour et sont effacées à la prochaine lecture de cette liste.</p>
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
            <p>Ces deux bibliothèques sont servies directement depuis CloudDrop sous licence MIT. Consultez les avis de droit d’auteur et les licences de <a href="/assets/vendor/bootstrap/LICENSE.txt">Bootstrap 5.3.0</a> et de <a href="/assets/vendor/bootstrap-icons/LICENSE.txt">Bootstrap Icons 1.11.3</a>.</p>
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

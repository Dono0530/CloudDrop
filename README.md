# CloudDrop

CloudDrop est une application auto-hébergée de dépôt, d’organisation et de partage de fichiers. Elle utilise PHP, MySQL, Bootstrap et Apache, avec un thème clair/sombre et une interface adaptée aux téléphones.

## Fonctionnalités

- Comptes avec inscription ouverte, profil complet (photo privée, stockage, statistiques et sécurité) et connexion protégée contre les tentatives répétées.
- Téléversement découpé en morceaux de 10 Mo, jusqu’à 100 Go par fichier et 100 Go cumulés par compte, extensions autorisées avec contrôle MIME et deux transferts simultanés par compte.
- Les fichiers restent privés. Seuls leur propriétaire, les personnes auxquelles le dossier a été partagé et les détenteurs d’un lien valide peuvent les lire. Les administrateurs n’ont pas accès au contenu.
- Dossiers personnels et partages nominatifs entre comptes CloudDrop. Un partage donne accès en lecture seule ou en lecture et écriture ; il s’étend aux sous-dossiers.
- Gestion de ses liens de partage de fichiers : durée, mot de passe, nombre maximal de téléchargements, aperçu, historique et révocation.
- Aperçu des images, PDF, vidéos, fichiers audio et formats texte pris en charge.
- Administration : utilisateurs, rôles, bannissements, journal d’activité, maintenance et blocages séparés des téléversements et téléchargements.

Les fichiers ne sont pas publiés sur l’accueil et ne sont pas accessibles sans connexion, partage de dossier ou jeton de lien valide. Le superadmin `Dono0530` peut gérer les autres administrateurs ; aucun compte ne peut le bannir ou le supprimer depuis le panneau.

## Prérequis

- PHP 8.2 ou plus récent, avec PDO MySQL, Fileinfo et OpenSSL avec AES-256-GCM.
- MySQL 8.0 ou plus récent.
- Apache avec `mod_rewrite`, `mod_headers` et `AllowOverride All`. Nginx est possible, mais doit recevoir les règles de protection équivalentes.
- HTTPS pour toute installation accessible depuis Internet.
- Espace disque et limites d’hébergement compatibles avec les téléversements. Chaque requête d’upload contient un morceau de 10 Mo.

## Installation neuve

### 1. Récupérer le projet

Déployez les fichiers dans la racine du site. Pour récupérer la branche de développement :

~~~bash
git clone --branch dev https://github.com/Dono0530/CloudDrop.git
cd CloudDrop
~~~

La branche `main` est destinée à la production. N’activez pas une branche de développement sur un site public sans avoir vérifié ses changements.

### 2. Créer la base et importer le schéma

Créez une base et un utilisateur MySQL avec les droits limités à cette base, puis importez :

~~~bash
mysql -u UTILISATEUR -p NOM_BASE < config/schema.sql
~~~

Vous pouvez aussi importer `config/schema.sql` avec phpMyAdmin.

### 3. Configurer l’application

Copiez `config/config.example.php` vers `config/config.php`, puis renseignez les paramètres MySQL et les clés Turnstile. Gardez `config/config.php` privé et hors de Git.

Turnstile refuse l’inscription lorsque le contrôle Cloudflare ne peut pas être validé. Pour un développement local seulement, vous pouvez le désactiver dans la configuration.

### 4. Créer le superadmin

Créez le compte initial `Dono0530` avant d’ouvrir l’inscription au public. Fournissez le mot de passe dans une variable d’environnement temporaire appelée `CLOUDDROP_SUPERADMIN_PASSWORD`, puis exécutez :

~~~bash
php config/bootstrap_superadmin.php
~~~

Le mot de passe doit comporter au moins 12 caractères et au plus 72 octets. Le script s’exécute uniquement en ligne de commande et refuse de remplacer un compte existant. Supprimez la variable d’environnement après la création.

### 5. Préparer le stockage

Le processus PHP doit pouvoir écrire dans `uploads/`, `uploads/temp/` et `uploads/avatars/`. Le stockage reste dans ces dossiers et les règles Apache bloquent l’accès HTTP direct. Les photos de profil sont servies via `php/avatar.php` aux comptes connectés, sans URL directe vers le fichier stocké. Attribuez leur propriétaire au compte du serveur web et n’accordez pas d’écriture à tous les utilisateurs. Par exemple, adaptez ces commandes à l’hébergeur :

~~~bash
mkdir -p uploads/temp uploads/avatars
chmod 750 uploads uploads/temp uploads/avatars
~~~

### 6. Configurer le serveur et les limites PHP

Pointez le domaine vers la racine du projet, activez HTTPS et vérifiez que les règles `.htaccess` s’appliquent. Les fichiers déposés ne doivent jamais être exécutés ni accessibles directement.

Le fichier `php/.user.ini` prévoit 12 Mo par requête pour accepter un morceau de 10 Mo. Certains hébergeurs ou proxys ont aussi leur propre limite de requête ; réglez-la au-dessus de 10 Mo. Pour Nginx, bloquez directement l’accès aux répertoires `uploads/`, `config/` et `includes/`, aux fichiers sensibles et à tout dépôt Git.

### 7. Première connexion

Ouvrez le domaine en HTTPS, connectez-vous comme `Dono0530`, puis créez les autres comptes. L’inscription reste ouverte ; les nouveaux comptes ont le rôle utilisateur. N’attribuez pas un autre rôle superadmin manuellement.

Pour développer localement :

~~~bash
php -S 127.0.0.1:8000 -t .
~~~

Le serveur PHP intégré est réservé au développement, pas à l’hébergement public.

## Mise à jour d’une installation existante

1. Sauvegardez la base, `config/config.php` et l’ensemble de `uploads/`.
2. Déployez le code de la version choisie sans remplacer la configuration ni les fichiers déposés.
3. Avant d’activer le nouveau code, sélectionnez la bonne base et exécutez la migration unique :

~~~bash
mysql -u UTILISATEUR -p NOM_BASE < config/migrate_all.sql
~~~

Puis exécutez la migration dédiée au chiffrement et aux rôles :

~~~bash
mysql -u UTILISATEUR -p NOM_BASE < config/migrations/20261202_encryption_roles.sql
~~~

La migration est relançable. Elle couvre les changements de schéma historiques, les bannissements, les contrôles du site, le rôle superadmin, la table de partages nominatifs de dossiers et la photo de profil privée. Avec phpMyAdmin, sélectionnez la base puis importez ce même fichier. Ne lancez pas en parallèle les anciennes migrations individuelles.

La migration unifiée rend également privés tous les anciens fichiers publics puis retire le champ de visibilité. Pour une base qui a déjà reçu `migrate_all.sql`, vous pouvez exécuter uniquement `config/migrations/20261201_private_file_sharing.sql`. Sauvegardez la base avant l’exécution ; aucun fichier n’est supprimé.

Le script ciblé `config/migrations/20261201_folder_shares_superadmin.sql` ne met à jour que le rôle superadmin et les partages de dossiers. Utilisez `migrate_all.sql` pour une installation existante qui n’a pas déjà reçu toutes les migrations. Après la migration, `Dono0530` est superadmin si ce compte existe déjà ; utilisez le script de création initiale seulement si le compte n’existe pas.

Une installation neuve importe `config/schema.sql` et n’exécute pas de migration.

## Utilisation

### Fichiers

1. Dans Upload, choisissez les fichiers et leur dossier de destination. La création d’un dossier est disponible depuis cet écran.
2. Un fichier privé est consultable par son propriétaire, l’administration et les comptes disposant d’un accès au dossier qui le contient.
3. Les fichiers restent privés. Partagez un dossier à un pseudo en lecture ou écriture, ou créez un lien temporaire depuis Fichiers.
4. Dans Fichiers, ouvrez un dossier pour voir son contenu et ses sous-dossiers. Vous pouvez prévisualiser, télécharger, renommer, déplacer ou supprimer un fichier lorsque vos droits le permettent.

CloudDrop accepte par défaut les formats courants de documents, livres numériques, images, audio, vidéo, archives, code source, polices, bases de données et installateurs. Les formats exécutables sur le poste de la personne qui télécharge (`.exe`, `.msi`, `.apk`, scripts, etc.) sont autorisés comme fichiers privés mais sont toujours diffusés en pièce jointe : ils ne reçoivent jamais d’aperçu ni de type HTTP exécutable. Les formats interprétables par un serveur (`.php`, `.phar`, `.cgi`, `.asp`, `.jsp` et variantes) restent systématiquement refusés. Le type réel est vérifié par `finfo`, les doubles extensions sont contrôlées et les fichiers restent hors accès HTTP direct.

### Partager un dossier avec une personne

1. Dans Fichiers, cliquez sur l’icône de partage du dossier qui vous appartient.
2. Recherchez un compte par pseudo ; sélectionnez jusqu’à 10 destinataires.
3. Choisissez `Lecture seule` ou `Lecture et écriture`, puis enregistrez.

Le destinataire voit le dossier dans Fichiers et dans la page Mes liens. Le partage couvre aussi les sous-dossiers et les fichiers privés qui s’y trouvent. En lecture seule, il peut consulter et télécharger. En écriture, il peut téléverser, créer des sous-dossiers, renommer, déplacer et supprimer les fichiers du dossier. Il ne peut pas gérer le partage du dossier d’origine. Le propriétaire peut changer les droits ou révoquer l’accès depuis Mes liens ; le destinataire peut quitter le partage.

### Liens de partage de fichiers

1. Depuis Fichiers, créez un lien sur un fichier qui vous appartient.
2. Choisissez une durée, un éventuel mot de passe et une limite de téléchargements.
3. Envoyez le lien ; transmettez le mot de passe par un autre canal.
4. Dans Mes liens, vérifiez l’échéance, changez la durée ou la protection et révoquez les liens.

Un lien est un secret : toute personne qui le possède peut l’utiliser avant son expiration ou sa révocation. Les aperçus pris en charge sont journalisés et ne consomment pas la limite de téléchargements.

## Chiffrement et clé maître

CloudDrop chiffre chaque nouveau fichier par blocs AES-256-GCM de 64 Kio. Chaque fichier possède une clé de données distincte, elle-même chiffrée par une clé maître hors du dépôt et hors du webroot. Cela protège les fichiers contre le vol du disque, des sauvegardes ou d’un dump SQL ; cela ne protège pas une personne disposant d’un accès root au serveur et à la clé maître.

**La perte de la clé maître rend tous les fichiers définitivement irrécupérables.** Sauvegardez-la hors ligne, chiffrée et séparée de la base et des uploads. Ne la placez jamais dans Git, dans `config/config.php`, ni dans une sauvegarde de base MySQL.

Après avoir importé `config/migrations/20261202_encryption_roles.sql`, créez la clé hors webroot puis donnez-lui les droits du processus Apache :

~~~bash
doas mkdir -p /etc/clouddrop
doas php bin/generate_master_key.php /etc/clouddrop/master.key
doas chown apache:apache /etc/clouddrop/master.key
doas chmod 600 /etc/clouddrop/master.key
~~~

Dans `config/config.php`, définissez `ENCRYPTION_REQUIRED` à `true`, `ENCRYPTION_KEY_FILE` à `/etc/clouddrop/master.key` et `TRUSTED_PROXY_CIDRS` à l’adresse privée de la VM cloudflared. Avant activation, sauvegardez la base et `uploads/`, passez le service en maintenance, puis exécutez :

~~~bash
php bin/migrate_encryption.php --dry-run
php bin/migrate_encryption.php --batch=25
~~~

Relancez le second ordre jusqu’à ce qu’il ne reste plus de fichier legacy. Le script vérifie chaque fichier chiffré avant de supprimer l’original et s’arrête si l’espace libre est insuffisant. Conservez l’ancienne clé lors d’une rotation jusqu’à ce qu’une restauration complète ait été testée.

## Administration

Le panneau sépare la vue d’ensemble, les fichiers, les utilisateurs, les bannissements, le journal d’activité et les réglages de disponibilité.

- Un administrateur peut consulter les statistiques d’espace, bannir temporairement ou définitivement les utilisateurs et contrôler le service. Il voit les adresses IP réelles lorsque le tunnel est configuré, mais pas les noms ni le contenu des fichiers.
- Seul `Dono0530` (`super_admin`) peut attribuer ou retirer le rôle admin et supprimer un compte, après confirmation de son mot de passe.
- `Dono0530` ne peut pas être banni ni supprimé par les actions du panneau.
- Un bannissement temporaire affiche son motif, sa date de fin et le temps restant, côté administration et côté personne bannie.
- La maintenance laisse l’administration accessible. Les téléversements et les téléchargements/aperçus peuvent aussi être bloqués séparément.

| Action | Utilisateur | Admin | Super admin |
| --- | --- | --- | --- |
| Lire ses fichiers et les dossiers partagés | Oui | Oui, selon ses propres droits | Oui, selon ses propres droits |
| Lire les fichiers privés d’un autre compte | Non | Non | Non |
| Voir les statistiques de stockage globales | Non | Oui | Oui |
| Bannir un utilisateur | Non | Oui | Oui |
| Bannir ou modifier un admin | Non | Non | Oui |
| Promouvoir, rétrograder ou supprimer un admin | Non | Non | Oui, avec mot de passe |
| Modifier maintenance / uploads / téléchargements | Non | Oui | Oui |

## Cloudflare et adresses IP

Lorsque la requête vient d’une plage Cloudflare reconnue **ou d’un proxy déclaré dans `TRUSTED_PROXY_CIDRS`**, CloudDrop lit `CF-Connecting-IP`, puis `X-Forwarded-For` uniquement en secours. Pour le tunnel, ajoutez l’IP privée réelle de la VM cloudflared, par exemple `['192.168.1.96/32']`. Sans cela, Apache journalisera l’IP de la VM au lieu de celle du visiteur. Ne déclarez jamais un réseau large ou non maîtrisé.

Pour réellement masquer l’adresse IP de l’origine, configurez le pare-feu de l’hébergement pour refuser les connexions directes et n’autoriser que Cloudflare. Le proxy DNS seul ne protège pas l’origine si son adresse reste joignable.

## Sécurité et sauvegardes

- Le cookie de session est HttpOnly, SameSite=Lax et Secure sous HTTPS. Les sessions expirent après leur durée configurée.
- Les contrôles d’accès sont vérifiés sur le serveur. Les formulaires qui changent l’état utilisent CSRF et les requêtes SQL utilisent PDO préparé.
- En production, `APP_DEBUG` est désactivé : PHP n’affiche pas les erreurs au visiteur et les écrit dans le journal configuré par l’hébergement.
- Le quota cumulé par compte est de 100 Go par défaut (`USER_STORAGE_QUOTA`) ; l’écran d’envoi affiche l’espace consommé et restant. Les transferts actifs réservent leur taille dans ce quota. Un upload interrompu peut être repris pendant cinq minutes en sélectionnant à nouveau le même fichier après reconnexion ; les morceaux expirés sont supprimés par `php/maintenance/purge_uploads.php` (CLI uniquement). Planifiez-le toutes les cinq minutes : `*/5 * * * * php84 /var/www/clouddrop/php/maintenance/purge_uploads.php >/dev/null 2>&1`. Les fichiers stockés ne sont pas servis directement. Les aperçus et les téléchargements authentifiés utilisent des types contrôlés, diffusent les gros fichiers en flux et prennent en charge Range. Les liens de partage utilisant un jeton diffusent le fichier en flux avec prise en charge des requêtes Range.
- Pour analyser les fichiers avec ClamAV sans créer de copie en clair, installez et maintenez `clamd` avec `freshclam`, conservez son socket local non exposé, puis activez `ANTIVIRUS_ENABLED` dans `config/config.php`. CloudDrop transmet chaque bloc en clair à `clamd` pendant l’assemblage, avant l’enregistrement du fichier. Si l’analyse détecte un malware, ou si l’antivirus activé est indisponible, le fichier est refusé. Réglez `ANTIVIRUS_MAX_SCAN_BYTES` au plus à la valeur `StreamMaxLength` de `clamd` (et à une valeur cohérente avec `MAX_FILE_SIZE`) ; un fichier plus grand est refusé avant son transfert.
- Bootstrap et Bootstrap Icons sont épinglés à une version et vérifiés par SRI. La CSP autorise encore les scripts inline hérités du projet ; une politique avec nonce nécessitera une harmonisation ultérieure du JavaScript.
- Stockez les sauvegardes hors du webroot et testez leur restauration. Les fichiers uploadés et les journaux peuvent contenir des données privées.

## Vérification avant mise en production

Les contrôles statiques sans dépendance s’exécutent avec :

~~~bash
node --test tests/static-contracts.test.mjs
~~~

Les tests visuels doivent être effectués sur une instance PHP de test, en clair et en sombre :

- [ ] Bureau 1440 × 900 : navigation centrée, menus admin, fichiers, partages et fenêtres de dialogue.
- [ ] Tablette 768 × 1024 : menu replié, sections admin, formulaires et tableaux sans débordement de page.
- [ ] Téléphone 390 × 844 (et 360 px) : menu, sélecteur de dossier, création inline, upload, clavier virtuel et modales.
- [ ] Répéter ces parcours avec les thèmes clair et sombre.
- [ ] Vérifier qu’aucune table ou fenêtre ne déborde à 1024 px.
- [ ] Créer un compte ordinaire ; vérifier qu’il ne peut pas ouvrir l’administration ni changer de rôle.
- [ ] Connecter `Dono0530` ; attribuer le rôle admin puis le retirer. Vérifier qu’un admin ordinaire ne peut pas modifier les rôles.
- [ ] Essayer de bannir ou supprimer `Dono0530` par l’interface et par une requête forgée ; vérifier que le serveur refuse.
- [ ] Créer un dossier, le partager avec un autre compte en lecture, puis en écriture ; tester les sous-dossiers, la visibilité des fichiers privés, l’ajout, le renommage, le déplacement, la suppression, le changement de droits, la révocation et l’action « Quitter ».
- [ ] Vérifier qu’un compte sans partage ne peut ni ouvrir un dossier ni récupérer un fichier privé en modifiant l’URL ou l’identifiant.
- [ ] Téléverser des fichiers autorisés et un fichier à extension dangereuse ; vérifier la limite de deux transferts, la réservation du quota de 100 Go et la reprise/erreur d’un transfert interrompu.
- [ ] Vérifier l’aperçu, le téléchargement, les liens de partage, leurs mots de passe, leur expiration, leur quota et leur révocation.
- [ ] Bloquer puis réactiver les uploads et downloads depuis l’administration ; vérifier que les pages et endpoints affichent le bon refus.
- [ ] Vérifier le nettoyage après expiration avec `php/maintenance/purge_uploads.php`, les logs, les permissions Cloudflare et l’impossibilité d’ouvrir directement `uploads/`, `config/`, `includes/` et `.git/`.

La revue de sécurité détaillée, ses limites et le tableau des harmonisations sont dans [SECURITY_REVIEW.md](SECURITY_REVIEW.md).

## Structure utile

- `config/` : configuration d’exemple, base de données, schéma et migrations.
- `includes/` : authentification, contrôles d’accès, gestion des fichiers et composants de navigation.
- `admin/` : panneau d’administration et vues séparées.
- `php/` : pages utilisateur et endpoints de téléversement, téléchargement, aperçu et partage.
- `css/modern.css`, `js/theme.js`, `js/upload.js` : interface, thèmes et téléversement.

Ne commitez jamais `config/config.php`, des mots de passe, des clés Cloudflare, une base réelle ou des fichiers téléversés.

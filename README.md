# CloudDrop

CloudDrop est une application auto-hébergée de dépôt, d’organisation et de partage de fichiers. Elle utilise PHP, MySQL, Bootstrap et Apache, avec un thème clair/sombre et une interface adaptée aux téléphones.

## Fonctionnalités

- Comptes avec inscription ouverte, profil complet (photo privée, stockage, statistiques et sécurité) et connexion protégée contre les tentatives répétées.
- Téléversement reprenable en morceaux chiffrés de 8 Mio, jusqu’à 100 Go par fichier et 100 Go cumulés par compte, extensions autorisées avec contrôle MIME et deux fichiers simultanés par compte.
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
- Espace disque et limites d’hébergement compatibles avec les téléversements. Chaque requête d’upload contient un morceau de 8 Mio.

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

Le stockage doit être hors de la racine du site. Configurez `UPLOAD_DIR` et `TEMP_DIR` comme dans `config/config.example.php` et donnez accès uniquement au compte PHP. Avec mod_php, le compte est généralement `apache`; avec PHP-FPM, vérifiez `user` et `group` dans `/etc/php82/php-fpm.d/www.conf`. Les photos de profil sont également hors du webroot et servies par `php/avatar.php` après contrôle de session :

~~~bash
doas mkdir -p /var/lib/clouddrop/files/avatars /var/lib/clouddrop/temp
doas chown -R apache:apache /var/lib/clouddrop
doas chmod 700 /var/lib/clouddrop /var/lib/clouddrop/files /var/lib/clouddrop/files/avatars /var/lib/clouddrop/temp
~~~

Sur une installation existante, mettez à jour les définitions déjà présentes dans `config/config.php` : `UPLOAD_DIR` doit pointer vers `/var/lib/clouddrop/files/`, `TEMP_DIR` vers `/var/lib/clouddrop/temp/`, `AVATAR_DIR` vers `/var/lib/clouddrop/files/avatars/`, `CHUNK_SIZE` doit valoir `8388608`, `UPLOAD_CHUNK_CONCURRENCY` doit valoir `2`, `UPLOAD_RESUME_TTL` doit valoir `86400`, et `ENCRYPTION_REQUIRED` doit être activé avec `ENCRYPTION_KEY_FILE` configuré. Conservez les limites de 100 Go par fichier et par compte et la limite de deux fichiers simultanés. Copiez les fichiers existants avant de redémarrer l’application ; gardez les noms de stockage inchangés pour que les références de la base continuent de fonctionner :

~~~bash
doas mkdir -p /var/lib/clouddrop/files/avatars /var/lib/clouddrop/temp
doas apk add rsync
doas rsync -a --exclude='/temp/' --exclude='/.htaccess' uploads/ /var/lib/clouddrop/files/
doas chown -R apache:apache /var/lib/clouddrop
doas chmod 700 /var/lib/clouddrop /var/lib/clouddrop/files /var/lib/clouddrop/files/avatars /var/lib/clouddrop/temp
~~~

Remplacez `apache:apache` par le compte effectif du processus PHP-FPM, si nécessaire. Vérifiez la copie et les droits avant de retirer l’ancien répertoire `uploads/`. La clé maître existante doit rester disponible et lisible uniquement par le processus PHP.

### 6. Configurer le serveur et les limites PHP

Pointez le domaine vers la racine du projet, activez HTTPS et vérifiez que les règles `.htaccess` s’appliquent. Les fichiers déposés ne doivent jamais être exécutés ni accessibles directement.

Le fichier `php/.user.ini` prévoit 16 Mo par requête pour accepter un morceau de 8 Mio avec une marge. Les blocs sont écrits en flux et l’assemblage/chiffrement est réalisé par un script CLI planifié, afin que le dernier bloc ne déclenche pas une réponse de plusieurs minutes via Cloudflare. Sur Apache, gardez `TimeOut` à au moins 120 secondes et vérifiez que `LimitRequestBody` autorise 16 Mio. Ajoutez aussi cette règle dans la configuration Apache, même si le chemin n’est normalement pas routable :

Sur Alpine, installez Fileinfo pour la même version PHP que le serveur web et la CLI. Par exemple, pour PHP 8.4 :

~~~bash
doas apk add php84-fileinfo
php84 -m | grep -i '^fileinfo$'
~~~

Pour PHP 8.2, remplacez par `php82-fileinfo` et `php82`. Redémarrez PHP-FPM et Apache après l’installation, puis vérifiez que Fileinfo est actif dans les deux SAPI.

~~~bash
doas rc-service php-fpm84 restart
doas rc-service apache2 restart
~~~

Pour PHP 8.2, utilisez le service `php-fpm82`. Avec mod_php, redémarrez seulement Apache.

~~~apache
TimeOut 120
<Directory "/var/lib/clouddrop">
    Require all denied
    Options -Indexes -ExecCGI
    <IfModule mod_php.c>
        php_admin_flag engine off
    </IfModule>
</Directory>
<Directory "/var/www/clouddrop/php">
    LimitRequestBody 16777216
    <IfModule mod_php.c>
        php_admin_value upload_max_filesize 16M
        php_admin_value post_max_size 16M
        php_admin_value memory_limit 64M
        php_admin_value max_execution_time 300
        php_admin_value max_input_time 300
    </IfModule>
</Directory>
~~~

Gardez également le refus HTTP et la désactivation PHP de `uploads/.htaccess` comme secours pour un ancien stockage encore sous le webroot. Pour Nginx, bloquez directement `config/`, `includes/`, `bin/`, `tests/`, `uploads/` et le chemin externe si un alias existe.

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
3. Configurez `UPLOAD_DIR`, `TEMP_DIR`, `AVATAR_DIR`, `CHUNK_SIZE=8388608`, `UPLOAD_CHUNK_CONCURRENCY=2`, `UPLOAD_RESUME_TTL=86400`, `ENCRYPTION_REQUIRED=true` et le chemin de la clé maître dans `config/config.php`. Copiez `uploads/` vers `/var/lib/clouddrop/files/` avec les commandes de la section « Préparer le stockage » et vérifiez les droits du compte PHP.
4. Avant d’activer le nouveau code, sélectionnez la bonne base et exécutez la migration unique :

~~~bash
mysql -u UTILISATEUR -p NOM_BASE < config/migrate_all.sql
~~~

5. Puis exécutez la migration dédiée au chiffrement et aux rôles :

~~~bash
mysql -u UTILISATEUR -p NOM_BASE < config/migrations/20261202_encryption_roles.sql
~~~

La migration est relançable. Elle couvre les changements de schéma historiques, les bannissements, les contrôles du site, le rôle superadmin, la table de partages nominatifs de dossiers, la photo de profil privée et le type MIME des fichiers. Avec phpMyAdmin, sélectionnez la base puis importez ce même fichier. Ne lancez pas en parallèle les anciennes migrations individuelles.

La migration unifiée rend également privés tous les anciens fichiers publics puis retire le champ de visibilité. Pour une base qui a déjà reçu `migrate_all.sql`, vous pouvez exécuter uniquement `config/migrations/20261201_private_file_sharing.sql`. Sauvegardez la base avant l’exécution ; aucun fichier n’est supprimé.

Le script ciblé `config/migrations/20261201_folder_shares_superadmin.sql` ne met à jour que le rôle superadmin et les partages de dossiers. Utilisez `migrate_all.sql` pour une installation existante qui n’a pas déjà reçu toutes les migrations. Après la migration, `Dono0530` est superadmin si ce compte existe déjà ; utilisez le script de création initiale seulement si le compte n’existe pas.

Une installation neuve importe `config/schema.sql` et n’exécute pas de migration. `config/migrate_all.sql` ajoute aussi le champ MIME validé en base; la migration autonome `config/migrations/20261207_upload_mime_type.sql` permet d’appliquer seulement ce changement.

## Utilisation

### Fichiers

1. Dans Upload, choisissez les fichiers et leur dossier de destination. La création d’un dossier est disponible depuis cet écran.
2. Un fichier privé est consultable par son propriétaire, l’administration et les comptes disposant d’un accès au dossier qui le contient.
3. Les fichiers restent privés. Partagez un dossier à un pseudo en lecture ou écriture, ou créez un lien temporaire depuis Fichiers.
4. Dans Fichiers, ouvrez un dossier pour voir son contenu et ses sous-dossiers. Vous pouvez prévisualiser, télécharger, renommer, déplacer ou supprimer un fichier lorsque vos droits le permettent.

CloudDrop accepte les formats courants de documents, livres numériques, images, audio, vidéo, archives, sources compilées, polices et bases de données. Les scripts interprétés, exécutables, installateurs et documents Office avec macros (`.php`, `.phar`, `.sh`, `.py`, `.js`, `.exe`, `.msi`, `.apk`, `.jar`, `.xlsm` et variantes) sont refusés, y compris derrière une double extension. `finfo` contrôle le fichier assemblé avant chiffrement. Le type validé est enregistré en base et réutilisé au téléchargement avec `Content-Disposition: attachment` et `X-Content-Type-Options: nosniff`.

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

**La perte de la clé maître rend tous les fichiers définitivement irrécupérables.** Sauvegardez-la hors ligne, chiffrée et séparée de la base et des uploads. Ne la placez jamais dans Git, dans `config/config.php`, ni dans une sauvegarde de base MySQL. CloudDrop refuse une clé située dans le webroot ou, sous Linux, lisible par le groupe ou les autres comptes.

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
- Les contrôles d’accès sont vérifiés sur le serveur. Les formulaires qui changent l’état utilisent CSRF et les requêtes SQL utilisent PDO préparé. Les confirmations de mot de passe pour une action sensible sont aussi limitées à 5 essais par IP et 10 essais par compte sur la fenêtre `LOGIN_LOCKOUT_TIME` (15 minutes par défaut).
- En production, `APP_DEBUG` est désactivé : PHP n’affiche pas les erreurs au visiteur et les écrit dans le journal configuré par l’hébergement.
- Le quota cumulé par compte est de 100 Go par défaut (`USER_STORAGE_QUOTA`) ; l’écran d’envoi affiche l’espace consommé et restant. Les transferts actifs réservent leur taille avant la réception du premier bloc. Une reprise est conservée 24 heures; après rechargement, il faut sélectionner à nouveau le même fichier. Chaque bloc a un SHA-256 vérifié côté serveur, et les blocs repris sont comparés au fichier local. À la réception du dernier morceau, les fichiers jusqu’à `UPLOAD_SYNC_FINALIZE_MAX_SIZE` (16 Mio par défaut) sont finalisés immédiatement dans la requête ; les fichiers plus grands lancent immédiatement un worker PHP CLI détaché. Le binaire est configurable dans `PHP_CLI_BINARY` et vérifié comme CLI avant lancement. Les transferts en échec temporaire restent conservés et sont réessayés avec délai. Les erreurs de schéma sont détectées avant d’accepter les morceaux, et `php/maintenance/finalize_uploads.php` contourne les politiques HTTP en CLI. Vérifiez le schéma après migration avec `php84 bin/check_schema.php`.

Le cron ne sert que de filet de sécurité : il relance les transferts en attente ou dont le worker s’est arrêté, et purge les données expirées. Sur Alpine, ajoutez ces lignes dans `/etc/crontabs/apache` (remplacez `/usr/bin/php84` si `command -v php84` indique un autre chemin) :

Le module Fileinfo doit être activé pour PHP dans le serveur web et dans la CLI. Dans `php/.user.ini`, les limites sont réglées à 16 Mo pour `post_max_size` et `upload_max_filesize`, et à 64 Mo pour `memory_limit`; adaptez la configuration PHP-FPM ou mod_php si ce fichier n’est pas chargé par votre SAPI. Le proxy doit autoriser les requêtes de 16 Mo. `CHUNK_SIZE` est fixé à 8 Mio; l’interface et l’API limitent à deux morceaux en cours par fichier et deux fichiers simultanés par compte, soit quatre requêtes de 8 Mio au plus en vol par compte.

~~~cron
* * * * * /usr/bin/php84 /var/www/clouddrop/php/maintenance/finalize_uploads.php >> /var/log/clouddrop-upload-finalizer.log 2>&1
*/5 * * * * /usr/bin/php84 /var/www/clouddrop/php/maintenance/purge_uploads.php >> /var/log/clouddrop-upload-finalizer.log 2>&1
~~~

Les fichiers stockés sont chiffrés, hors webroot et jamais servis directement. Les aperçus sont limités aux types sûrs; les téléchargements authentifiés et par lien utilisent le MIME validé en base, diffusent en flux et prennent en charge Range.
- Apache refuse explicitement l’accès HTTP à `config/`, `includes/`, `bin/`, `tests/` et `uploads/`. Si vous utilisez Nginx, reproduisez ce refus dans le vhost : `location ~ ^/(?:config|includes|bin|tests|uploads)(?:/|$) { deny all; return 404; }`.
- Bootstrap et Bootstrap Icons sont épinglés à une version et vérifiés par SRI. La CSP autorise encore les scripts inline hérités du projet ; une politique avec nonce nécessitera une harmonisation ultérieure du JavaScript.
- Stockez les sauvegardes hors du webroot et testez leur restauration. Les fichiers uploadés et les journaux peuvent contenir des données privées.

## Vérification avant mise en production

Les contrôles statiques sans dépendance s’exécutent avec :

~~~bash
node --test tests/static-contracts.test.mjs
~~~

Les tests de validation MIME nécessitent Fileinfo :

~~~bash
php tests/upload-policy.test.php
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
- [ ] Vérifier le nettoyage après expiration avec `php/maintenance/purge_uploads.php`, les logs, les permissions Cloudflare et l’impossibilité d’ouvrir directement `uploads/`, `config/`, `includes/`, `bin/`, `tests/` et `.git/`.

La revue de sécurité détaillée, ses limites et le tableau des harmonisations sont dans [SECURITY_REVIEW.md](SECURITY_REVIEW.md).

## Structure utile

- `config/` : configuration d’exemple, base de données, schéma et migrations.
- `includes/` : authentification, contrôles d’accès, gestion des fichiers et composants de navigation.
- `admin/` : panneau d’administration et vues séparées.
- `php/` : pages utilisateur et endpoints de téléversement, téléchargement, aperçu et partage.
- `css/modern.css`, `js/theme.js`, `js/upload.js` : interface, thèmes et téléversement.

Ne commitez jamais `config/config.php`, des mots de passe, des clés Cloudflare, une base réelle ou des fichiers téléversés.

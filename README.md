# CloudDrop

CloudDrop est une application auto-hébergée de dépôt, d’organisation et de partage de fichiers. Elle utilise PHP, MySQL, Bootstrap et Apache, avec un thème clair/sombre et une interface adaptée aux téléphones.

## Synchronisation multi-PC

Le profil web gère les appareils connectés. L’application Windows gère les dossiers et les invitations. Avant de mettre cette version en ligne, appliquer la [migration dédiée](config/migrations/20261229_sync.sql) après le schéma principal et suivre le [guide de déploiement](sync/deploy/README.md). La [prise en main](sync/README.md) décrit les premiers transferts et la récupération des copies en conflit.

## Fonctionnalités

- Comptes avec inscription ouverte, profil complet (photo privée, stockage, statistiques et sécurité) et connexion protégée contre les tentatives répétées.
- Téléversement reprenable en morceaux chiffrés de 8 Mio, jusqu’à 100 Go par fichier et 100 Go cumulés par compte ; tout type de fichier est accepté et deux transferts peuvent être actifs par compte.
- Les fichiers restent privés. Seuls leur propriétaire, les personnes auxquelles le dossier a été partagé et les détenteurs d’un lien valide peuvent les lire. Les administrateurs n’ont pas accès au contenu.
- Dossiers personnels et partages nominatifs entre comptes CloudDrop. Un partage donne accès en lecture seule ou en lecture et écriture ; il s’étend aux sous-dossiers.
- Gestion de ses liens de partage de fichiers : durée, mot de passe, nombre maximal de téléchargements, aperçu, historique et révocation.
- Aperçu des images, PDF, vidéos, fichiers audio et formats texte pris en charge.
- Administration : utilisateurs, rôles, bannissements, journal d’activité, maintenance et blocages séparés des téléversements et téléchargements.

Les fichiers ne sont pas publiés sur l’accueil et ne sont pas accessibles sans connexion, partage de dossier ou jeton de lien valide. Le compte dont l’identifiant correspond à `SUPER_ADMIN_ID` et dont le rôle est `super_admin` peut gérer les autres administrateurs ; aucun compte ne peut le bannir ou le supprimer depuis le panneau.

## Messagerie transactionnelle

CloudDrop peut utiliser un compte Stalwart dédié via JMAP sur HTTPS (extension PHP cURL). Les utilisateurs peuvent confirmer leur adresse depuis l’inscription ou leur profil, récupérer leur mot de passe local via une adresse vérifiée et recevoir les notifications de sécurité. Une adresse vérifiée par Google devient automatiquement l’adresse de sécurité si aucune autre adresse n’est déjà vérifiée. Elle reste valide après dissociation de Google. Le superadministrateur principal conserve sa procédure de récupération administrative.

Sur une installation existante, appliquez `config/migrations/20261217_transactional_email.sql`. Configurez `MAIL_JMAP_URL`, `MAIL_ADDRESS`, `MAIL_SITE_URL` et `MAIL_PASSWORD_FILE` dans `config/config.php`, puis activez `MAIL_ENABLED`. Placez le mot de passe du compte Stalwart dans le fichier indiqué, hors webroot et lisible uniquement par le processus PHP et l’administrateur, puis testez l’envoi. Les enregistrements MX et les règles de réception doivent acheminer les réponses à l’adresse de support.

La tâche `php/maintenance/purge_logs.php` nettoie également les liens expirés et les compteurs d’envoi.

## Prérequis

- PHP 8.2 ou plus récent, avec PDO MySQL, Intl pour normaliser les noms en NFC, et OpenSSL avec AES-256-GCM. Fileinfo est recommandé pour enregistrer le MIME informatif.
- MySQL 8.0 ou plus récent.
- Apache avec `mod_rewrite`, `mod_headers` et `AllowOverride All`. Nginx est possible, mais doit recevoir les règles de protection équivalentes.
- HTTPS pour toute installation accessible depuis Internet.
- Espace disque et limites d’hébergement compatibles avec les téléversements. Chaque requête d’upload contient un morceau de 8 Mio.

## Moteur Go obligatoire pour les envois

Depuis la racine du dépôt, compilez le programme pour la machine cible. PHP doit pouvoir lancer `proc_open` et exécuter le binaire. Installez-le avant de déployer le code PHP.

~~~sh
CGO_ENABLED=0 go build -trimpath -o /tmp/clouddrop-upload ./bin/upload-worker.go
doas install -d -m 755 /usr/local/libexec
doas install -m 755 /tmp/clouddrop-upload /usr/local/libexec/clouddrop-upload
php84 tests/upload-v2.test.php
~~~

Chaque morceau passe par Go pour le SHA-256 et le chiffrement temporaire. PHP contrôle les droits, la reprise et la finalisation. Aucun port supplémentaire. Le filtre de comptes pilotes a été retiré. Les pages utilisent les routes courtes de `.htaccess`, avec redirection des anciens liens GET et HEAD. L’URI de rappel enregistrée chez Google reste inchangée.

## Installation neuve

### 1. Récupérer le projet

Déployez les fichiers dans la racine du site. Pour récupérer la branche de développement :

~~~bash
git clone --branch upload https://github.com/Dono0530/CloudDrop.git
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

Sur une installation existante, mettez à jour les définitions déjà présentes dans `config/config.php` : `UPLOAD_DIR` doit pointer vers `/var/lib/clouddrop/files/`, `TEMP_DIR` vers `/var/lib/clouddrop/temp/`, `AVATAR_DIR` vers `/var/lib/clouddrop/files/avatars/`, `CHUNK_SIZE` doit valoir `8388608`, `UPLOAD_CHUNK_CONCURRENCY` doit valoir `3`, `UPLOAD_RESUME_TTL` doit valoir `600`, et `ENCRYPTION_REQUIRED` doit être activé avec `ENCRYPTION_KEY_FILE` configuré. Conservez les limites de 100 Go par fichier et par compte et la limite de deux fichiers simultanés. Copiez les fichiers existants avant de redémarrer l’application ; gardez les noms de stockage inchangés pour que les références de la base continuent de fonctionner :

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

Le fichier `php/.user.ini` prévoit 16 Mo par requête pour accepter un morceau de 8 Mio avec une marge. À l’arrivée du dernier bloc, un worker PHP CLI détaché assemble, hache et chiffre les données en flux ; le navigateur relance le worker par polling si nécessaire. Aucun cron de finalisation n’est requis. Sur Apache, gardez `TimeOut` à au moins 120 secondes et vérifiez que `LimitRequestBody` autorise 16 Mio. Ajoutez aussi cette règle dans la configuration Apache, même si le chemin n’est normalement pas routable :

Sur Alpine, installez Intl pour la même version PHP que le serveur web et la CLI afin que les noms Unicode soient normalisés en NFC. Fileinfo peut aussi être installé pour fournir le MIME informatif ; son absence ou une détection indéterminée ne bloque pas l’upload. Pour PHP 8.4 :

~~~bash
doas apk add php84-intl php84-fileinfo
php84 -m | grep -E '^(intl|fileinfo)$'
~~~

Pour PHP 8.2, remplacez par `php82-intl`, `php82-fileinfo` et `php82`. Redémarrez PHP-FPM et Apache après l’installation, puis vérifiez qu’Intl est actif dans les deux SAPI.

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
3. Configurez `UPLOAD_DIR`, `TEMP_DIR`, `AVATAR_DIR`, `CHUNK_SIZE=8388608`, `UPLOAD_CHUNK_CONCURRENCY=3`, `UPLOAD_RESUME_TTL=600`, `ENCRYPTION_REQUIRED=true` et le chemin de la clé maître dans `config/config.php`. Copiez `uploads/` vers `/var/lib/clouddrop/files/` avec les commandes de la section « Préparer le stockage » et vérifiez les droits du compte PHP.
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

Le script ciblé `config/migrations/20261201_folder_shares_superadmin.sql` ne met à jour que le rôle superadmin et les partages de dossiers. Utilisez `migrate_all.sql` pour une installation existante qui n’a pas déjà reçu toutes les migrations. Aucune migration ne confère de privilèges selon le pseudo. Vérifiez le rôle existant et réglez `SUPER_ADMIN_ID` sur l’identifiant immuable du compte principal.

Une installation neuve importe `config/schema.sql` et n’exécute pas de migration. `config/migrate_all.sql` ajoute aussi le MIME informatif, le niveau de risque et l’empreinte SHA-256. Si cette migration unifiée a déjà été appliquée, exécutez `20261215_upload_risk_sha.sql` après les migrations de chiffrement et de MIME.

Pour une base existante, l’ordre recommandé est `config/migrate_all.sql`, puis `config/migrations/20261202_encryption_roles.sql`, puis `config/migrations/20261215_upload_risk_sha.sql` afin de copier les empreintes historiques après l’ajout de `plain_sha256`. La migration du 15 décembre est relançable. Vérifiez ensuite avec `php84 bin/check_schema.php` avant de réactiver les uploads.

## Utilisation

### Fichiers

1. Dans Upload, choisissez les fichiers et leur dossier de destination. La création d’un dossier est disponible depuis cet écran.
2. Un fichier privé est consultable par son propriétaire et les comptes disposant d’un accès au dossier qui le contient. Les administrateurs n’accèdent ni au contenu ni aux noms privés.
3. Les fichiers restent privés. Partagez un dossier à un pseudo en lecture ou écriture, ou créez un lien temporaire depuis Fichiers.
4. Dans Fichiers, ouvrez un dossier pour voir son contenu et ses sous-dossiers. Vous pouvez prévisualiser, télécharger, renommer, déplacer ou supprimer un fichier lorsque vos droits le permettent.

CloudDrop accepte tout nom de fichier sûr et tout contenu, quelle que soit l’extension ou le MIME détecté. Le contenu est stocké comme un blob opaque chiffré hors du webroot : le serveur ne l’exécute pas, ne l’extrait pas et ne le décompresse pas. Le MIME trouvé par Fileinfo est une métadonnée indicative ; s’il manque ou vaut `application/octet-stream`, l’upload continue.

Les téléchargements sont toujours envoyés en `application/octet-stream` avec `Content-Disposition: attachment`, `nosniff`, CSP sandbox et une politique same-origin. Les aperçus exigent un MIME détecté cohérent avec l’extension et se limitent aux images raster, PDF, audio/vidéo courants et texte brut. HTML, SVG, XML, JavaScript et XHTML ne sont jamais prévisualisés. Les exécutables, scripts, archives, installateurs, macros Office et documents actifs sont marqués « Exécutable / Script / Archive ». Les liens publics vers ces fichiers sont bloqués par défaut. Un destinataire de dossier partagé doit confirmer le téléchargement d’un fichier signalé.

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
- Seul le compte `SUPER_ADMIN_ID` ayant le rôle `super_admin` peut attribuer ou retirer le rôle admin et supprimer un compte, après confirmation de son mot de passe.
- Le compte principal ne peut pas être banni ni supprimé par les actions du panneau.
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

- Le cookie de session est HttpOnly, SameSite=Lax et Secure sous HTTPS. La connexion persiste après fermeture du navigateur et expire après 30 jours d’inactivité par défaut (SESSION_LIFETIME en secondes).
- Les contrôles d’accès sont vérifiés sur le serveur. Les formulaires qui changent l’état utilisent CSRF et les requêtes SQL utilisent PDO préparé. Les confirmations de mot de passe pour une action sensible sont aussi limitées à 5 essais par IP et 10 essais par compte sur la fenêtre `LOGIN_LOCKOUT_TIME` (15 minutes par défaut).
- En production, `APP_DEBUG` est désactivé : PHP n’affiche pas les erreurs au visiteur et les écrit dans le journal configuré par l’hébergement.
- Le quota cumulé par compte est de 100 Go par défaut (`USER_STORAGE_QUOTA`) ; l’écran d’envoi affiche l’espace consommé et restant. Les transferts actifs réservent leur taille avant la réception du premier bloc. Une reprise est conservée 10 minutes. Après rechargement, il faut sélectionner à nouveau le même fichier. Chaque bloc a un SHA-256 vérifié côté serveur, et les blocs repris sont comparés au fichier local. À la réception du dernier morceau, les fichiers jusqu’à `UPLOAD_SYNC_FINALIZE_MAX_SIZE` (16 Mio par défaut) sont finalisés immédiatement dans la requête ; les fichiers plus grands lancent immédiatement un worker PHP CLI détaché. Le binaire est configurable dans `PHP_CLI_BINARY` et vérifié comme CLI avant lancement. Les transferts en échec temporaire restent conservés et sont réessayés avec délai. Les erreurs de schéma sont détectées avant d’accepter les morceaux, et `php/maintenance/finalize_uploads.php` contourne les politiques HTTP en CLI. Vérifiez le schéma après migration avec `php84 bin/check_schema.php`.

Un cron n’est pas requis pour finaliser les uploads. Le polling du navigateur relance les transferts en attente. Sur Alpine, vous pouvez planifier uniquement la purge des données expirées dans `/etc/crontabs/apache` (remplacez `/usr/bin/php84` si `command -v php84` indique un autre chemin) :

Intl doit être activé pour PHP dans le serveur web et dans la CLI afin de garantir la normalisation NFC des noms Unicode. Fileinfo est facultatif : sans détection, le MIME enregistré vaut `application/octet-stream` et les uploads continuent, mais les aperçus sont refusés faute de MIME fiable. Dans `php/.user.ini`, les limites sont réglées à 16 Mo pour `post_max_size` et `upload_max_filesize`, et à 64 Mo pour `memory_limit`; adaptez la configuration PHP-FPM ou mod_php si ce fichier n’est pas chargé par votre SAPI. Le proxy doit autoriser les requêtes de 16 Mo. `CHUNK_SIZE` est fixé à 8 Mio; l’interface et l’API limitent à trois morceaux en cours par fichier et deux fichiers simultanés par compte, soit six requêtes de 8 Mio au plus en vol par compte.

~~~cron
* * * * * /usr/bin/php84 /var/www/clouddrop/php/maintenance/purge_uploads.php >> /var/log/clouddrop-upload-finalizer.log 2>&1
~~~

Les fichiers stockés sont chiffrés, hors webroot et jamais servis directement. Les réponses de téléchargement ne réutilisent jamais le MIME de la base. `UPLOAD_MIN_FREE_BYTES` garde au moins 1 Gio libre par défaut sur les volumes temporaires et de stockage final avant de réserver un nouvel upload.
- Apache refuse explicitement l’accès HTTP à `config/`, `includes/`, `bin/`, `tests/` et `uploads/`. Si vous utilisez Nginx, reproduisez ce refus dans le vhost : `location ~ ^/(?:config|includes|bin|tests|uploads)(?:/|$) { deny all; return 404; }`.
- Bootstrap et Bootstrap Icons sont épinglés à une version et vérifiés par SRI. La CSP autorise encore les scripts inline hérités du projet ; une politique avec nonce nécessitera une harmonisation ultérieure du JavaScript.
- Stockez les sauvegardes hors du webroot et testez leur restauration. Les fichiers uploadés et les journaux peuvent contenir des données privées.

## Vérification avant mise en production

Les contrôles statiques sans dépendance s’exécutent avec :

~~~bash
node --test tests/static-contracts.test.mjs
~~~

Les tests de politique nécessitent l’extension Intl pour vérifier la normalisation NFC :

~~~bash
php84 tests/upload-policy.test.php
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
- [ ] Téléverser des fichiers `.php`, `.sh`, `.exe`, `.html` et `.svg` sans les exécuter ; vérifier le téléchargement forcé, l’absence d’aperçu HTML/SVG, la limite de deux transferts, la réservation du quota et la reprise après interruption.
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

## Vérification des fichiers

CloudDrop ne réalise pas d’analyse antivirus. Les pages de partage avertissent les destinataires et demandent confirmation avant un téléchargement. Les fichiers à risque demandent aussi confirmation. Les vérifications antivirus et les droits de diffusion relèvent des utilisateurs.
## API personnelle v1

Appliquer config/migrations/20261223_api_keys.sql sur les installations existantes.
Dans Profil → Clés API, créer une clé par application. Utiliser uniquement HTTPS
et l’en-tête Authorization: Bearer avec la clé. Ne pas enregistrer de clé dans Git.
La révocation, l’expiration et le changement de session_version invalident la clé.

Client Python 3.9+ avec curl et CLOUDDROP_KEY dans l’environnement :

    python3 bin/clouddrop.py upload rapport.pdf
    python3 bin/clouddrop.py list --offset 0
    python3 bin/clouddrop.py download 42 copie.pdf
    python3 bin/clouddrop.py status IDENTIFIANT_DE_TRANSFERT

GET /api/v1/files liste les fichiers du propriétaire par pages de 100.
GET /api/v1/files?id=42 télécharge un fichier. POST /api/v1/files accepte
le corps binaire avec X-Transfer-Id (32 à 64 chiffres hexadécimaux minuscules
aléatoires par fichier), X-File-Name (encodage URL), X-File-Size (octets),
X-Chunk-Index (base zéro) et X-Chunk-Sha256 (optionnel). Blocs de 8 Mio,
sauf le dernier. Suivre GET /api/v1/files?transfer=IDENTIFIANT avec la même
clé jusqu’à complete=true (response.fileId), failed ou cancelled.
Une réponse positive au POST indique la réception du bloc, pas la fin du traitement.

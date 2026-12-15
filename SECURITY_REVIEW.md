# Revue de sécurité CloudDrop

Date : 2 décembre 2026
Périmètre : code PHP, JavaScript, CSS, SQL, règles Apache et documentation de la branche `dev`. Revue AppSec sur l'authentification, les sessions, RBAC, les uploads, les aperçus, les liens de partage, le chiffrement, les migrations et l'exposition HTTP.

## Audit AppSec — 2 décembre 2026

Les constats ci-dessous distinguent les défauts confirmés par lecture du code et vérification HTTP non destructive de `https://clouddrop.dono0530.online/`. Aucun test d’intrusion authentifié, envoi de fichier ni attaque de charge n’a été réalisé sur la production.

| Niveau | Fichier(s) | Type | Impact et preuve de concept minimale | Correctif appliqué |
| --- | --- | --- | --- | --- |
| Haute — corrigée | `.htaccess:24`, `bin/.htaccess`, `tests/.htaccess` | CWE-200 / CWE-425 — divulgation de fichiers internes | `HEAD /tests/static-contracts.test.mjs` renvoyait `200 OK` en production : les contrats internes et la structure de sécurité étaient lisibles. Les répertoires d’exploitation n’étaient pas bloqués par la règle racine. | Refus explicite des répertoires `config`, `includes`, `bin`, `tests` et `uploads` au niveau racine, complété par un refus local dans `bin/` et `tests/`. |
| Haute — corrigée | `includes/CryptoManager.php:241-270` | CWE-320 / CWE-732 — clé maître insuffisamment protégée | Une configuration erronée pouvait désigner une clé maîtresse dans le webroot ou avec des droits Unix groupe/monde, compromettant tous les fichiers chiffrés si elle était lue. | Résolution canonique, refus hors webroot obligatoire et refus des permissions Unix plus larges que `0600`. |
| Moyenne — corrigée | `bin/generate_master_key.php:4-9`, `bin/migrate_encryption.php:5-10` | CWE-209 — comportement d’erreur incorrect | Un appel HTTP direct à `bin/generate_master_key.php` renvoyait `500` car `STDERR` n’existe pas sous FPM/Apache. | Les scripts CLI répondent maintenant `404` hors CLI, avant toute écriture vers `STDERR`; Apache les bloque également. |
| Moyenne — corrigée | `php/share_preview.php:34-42` | CWE-79 / CWE-693 — défense XSS insuffisante | Un document prévisualisé par jeton était servi sans directive CSP `sandbox`. Un moteur de rendu de document vulnérable pouvait disposer de capacités inutiles dans l’origine du service. | CSP `sandbox` restrictive, `form-action 'none'`, `nosniff`, `X-Frame-Options` et `Cross-Origin-Resource-Policy: same-origin`. Les types texte sont toujours imposés en `text/plain`. |
| Moyenne — corrigée | `includes/Auth.php:196-239`, `admin/index.php`, `php/profile.php` | CWE-307 — tentatives illimitées de confirmation | Une session déjà authentifiée pouvait soumettre sans plafonnement le mot de passe demandé avant une suppression, un changement de rôle ou un changement de mot de passe. | Limite réutilisant la table `login_attempts` : 5 essais par IP et 10 par compte sur `LOGIN_LOCKOUT_TIME`; message explicite et purge des essais après confirmation valide. Aucune migration n’est nécessaire. |
| Faible — corrigée | `admin/index.php:117-121` | CWE-89 — SQL dynamique évitable | La durée de bannissement provenait d’une liste blanche, donc le scénario d’injection n’était pas exploitable, mais elle était interpolée dans la requête SQL. | Date de fin calculée puis liée par paramètre PDO, comme toutes les autres valeurs. |

### Contrôles confirmés sans anomalie exploitable

- Sessions : cookie HttpOnly, SameSite=Lax, Secure sous HTTPS, `session.use_strict_mode`, régénération à la connexion puis périodiquement, expiration absolue et jeton CSRF de 256 bits.
- Authentification : hash `PASSWORD_DEFAULT` avec rehash, mot de passe de 12 à 72 octets, réponses d’inscription non énumérantes, Turnstile refusé si la vérification serveur échoue, freinage par IP et compte au login.
- RBAC et bannissements : rôle relu en base à chaque requête; seul `Dono0530` est super-admin et exempté; les admins n’obtiennent aucun accès aux contenus privés par leur rôle.
- Fichiers : identifiants d’upload validés, chemins résolus dans `uploads/`, fragments et fichiers finaux sans liens symboliques, quota/réservations, extension et MIME contrôlés, stockage direct interdit par Apache.
- Partages : jetons `random_bytes(32)`, expiration contrôlée en base, mot de passe hashé, rate limiting par IP, contrôle d’accès aux aperçus/téléchargements, réponses Range bornées et noms de téléchargement neutralisés.
- Chiffrement : AES-256-GCM authentifié par blocs, DEK distincte par fichier, nonces dérivés d’un préfixe aléatoire et d’un index unique, clé maître de 32 octets lue depuis un fichier hors webroot.
- Base : PDO avec émulation de requêtes préparées désactivée; tris définis par une liste blanche; aucune concaténation de donnée HTTP dans une requête SQL identifiée.

### Risques résiduels et décisions à maintenir

- La CSP générale autorise encore `unsafe-inline` pour conserver les scripts et styles historiques : elle réduit moins bien l’impact d’une XSS que des nonces. La suppression complète demande une migration front dédiée, à planifier séparément.
- Les listes de réseaux Cloudflare sont figées dans le code et doivent être revues à chaque publication Cloudflare. `TRUSTED_PROXY_CIDRS` doit contenir uniquement l’IP privée exacte de cloudflared.
- La sécurité des permissions du compte MySQL, du pare-feu d’origine, des sauvegardes, de `AllowOverride` Apache et de la clé maître hors webroot reste une responsabilité de déploiement. Le refus `.htaccess` doit être reproduit dans Nginx.

## Addendum — chiffrement et rôles

Périmètre complémentaire : branche `feat/chiffrement-roles`, chiffrement au repos, confidentialité des administrateurs, rôle `super_admin`, provenance des IP et ressources front locales.

| Niveau | Fichier(s) | Scénario | Correctif appliqué |
| --- | --- | --- | --- |
| Critique — corrigé | `includes/FileManager.php`, `php/download_file.php`, `php/preview*.php`, `php/download.php` | Un admin pouvait ajouter un identifiant de fichier tiers dans une URL et lire, prévisualiser ou modifier un contenu privé. | Les droits admin sont supprimés de tous les contrôles de fichier/dossier ; seuls le propriétaire et les partages explicites sont acceptés côté serveur. |
| Critique — corrigé | `php/upload_chunk.php`, `includes/CryptoManager.php`, `includes/FileStream.php` | Un vol de disque, de sauvegarde ou de dump exposait le contenu des fichiers et leurs chunks. | DEK par fichier, chiffrement AES-256-GCM authentifié par blocs, DEK protégée par clé maître externe, chunks temporaires chiffrés et diffusion Range déchiffrée en flux. |
| Élevée — corrigé | `admin/index.php`, `admin/views/files.php`, `admin/views/admins.php` | Le panneau admin affichait noms, aperçus, téléchargements et suppression de tous les fichiers. | La section devient un bilan de stockage sans contenu privé. La gestion des rôles est réservée au super admin et demande son mot de passe. |
| Élevée — corrigé | `config/init.php`, `config/config.example.php` | Derrière cloudflared, l’IP journalisée était celle de la VM de tunnel ; accepter aveuglément les en-têtes permettrait l’usurpation. | `CF-Connecting-IP`/`X-Forwarded-For` ne sont lus que depuis les CIDR explicitement approuvés. |
| Moyenne — corrigé | `includes/FileManager.php`, migration `20261202_encryption_roles.sql` | Les noms privés étaient stockés et journalisés en clair. | Noms de fichiers/dossiers chiffrés en base ; nouveaux journaux génériques et nettoyage des anciens détails upload/delete/move. |
| Moyenne — corrigé | `css/modern.css`, `includes/Ui.php`, pages HTML, `.htaccess` | Flash blanc, CDN bloquant ou indisponible, cache court. | Thème défini avant le CSS, animations non masquantes, assets Bootstrap locaux, cache versionné long et compression Apache. |

Limites assumées : le chiffrement serveur ne protège pas contre un accès root capable de lire `/etc/clouddrop/master.key`; la clé doit être sauvegardée hors ligne. La migration de contenu nécessite une sauvegarde, une fenêtre de maintenance et suffisamment d’espace libre. Les tests PHP/MySQL et navigateur n’ont pas pu être exécutés ici faute d’environnement local ; les tests statiques sont passés.

## Résultat

Les contrôles d’accès aux fichiers et dossiers, les droits de partage lecture/écriture, la protection du superadmin, les sessions, les formulaires CSRF, les téléversements par morceaux, les aperçus et les liens de partage ont été relus. Aucun accès public direct au stockage n’est prévu : les règles Apache bloquent `uploads/`, et les contrôleurs vérifient les droits et les chemins avant de servir un fichier.

Les contrôles d’accès anonymes aux fichiers ont été retirés : seuls un compte autorisé, un partage de dossier ou un jeton de lien valide permettent l’accès. La migration de confidentialité n’a pas été exécutée sur la base de production. Les contrôles PHP et statiques de la présente révision sont documentés dans l’addendum ; l’application réelle des migrations, la validation MySQL et les tests visuels restent à effectuer sur l’instance de déploiement.

## Points repérés et corrections

| Niveau | Fichier(s) | Risque constaté | Correction |
| --- | --- | --- | --- |
| Élevée — corrigé | `includes/SiteControl.php:124-139` | Un compte administrateur banni pouvait garder ses privilèges dans sa session, car les bans étaient ignorés pour tous les administrateurs. | Le contrôle de ban s’applique désormais aux utilisateurs et administrateurs ; seul le compte `Dono0530` est exempté ; tout autre rôle `superadmin` en base est rétrogradé côté session. Le rôle est relu en base à chaque requête. |
| Politique remplacée (15/12/2026) | `includes/UploadPolicy.php`, `php/upload_chunk.php`, `php/maintenance/finalize_uploads.php` | L’ancienne validation par liste blanche MIME/extension empêchait les blobs opaques et n’apportait pas une garantie de sûreté. | Tous les types sont désormais acceptés après validation stricte du nom. Le MIME est indicatif, le contenu est chiffré sans exécution, les téléchargements sont neutralisés et les aperçus suivent une liste blanche distincte. Les fichiers à risque reçoivent un avertissement explicite ; voir l’addendum ci-dessous. |
| Moyenne — corrigé | `php/dashboard.php:183-187`, `auth/login.php:95` | Une valeur de journal ou de configuration affichée sans échappement pouvait injecter du HTML si la base ou la configuration contenait une valeur hostile. | Les actions de journal sont limitées pour leur classe CSS et échappées à l’affichage ; la clé Turnstile est échappée dans son attribut HTML. |
| Moyenne — corrigé | Pages HTML, Bootstrap et Bootstrap Icons | Les ressources CDN n’étaient pas protégées contre une modification du contenu fourni par le CDN. | Versions épinglées et attributs SRI ajoutés aux feuilles CSS et au JavaScript Bootstrap. |
| Faible — corrigé | `includes/Auth.php` | Un champ CSRF ou Turnstile envoyé sous forme de tableau pouvait provoquer une erreur PHP au lieu d’un refus propre. | Les fonctions rejettent les types inattendus sans erreur fatale ; les jetons Turnstile trop longs sont refusés. |
| Moyenne — corrigé | `admin/index.php:53-70` | Supprimer le propriétaire d’un dossier partagé pouvait laisser les fichiers des collaborateurs attachés à un dossier supprimé, donc invisibles dans la liste. | Les fichiers appartenant aux collaborateurs sont replacés à la racine avant la suppression des dossiers du compte. |
| Moyenne — corrigé | `php/maintenance/purge_uploads.php`, `php/upload_chunk.php:178-184` | Les morceaux abandonnés pouvaient rester sur disque pour les comptes inactifs et immobiliser leur quota. | Chaque morceau renouvelle son délai ; une commande CLI supprime les transferts inactifs de tous les comptes après le délai configuré. |
| Élevée — corrigé | `php/upload_chunk.php`, `includes/FileManager.php`, `config/config.example.php` | Avec une inscription ouverte, des transferts répétés pouvaient remplir le disque malgré la limite de deux envois simultanés. | Quota cumulé de 100 Go par compte ; la taille de chaque transfert actif est réservée sous verrou par compte. L’écran d’upload affiche l’usage et l’espace restant. |
| Élevée — corrigé | `includes/FileManager.php`, `php/download_file.php`, `php/preview.php`, `config/migrations/20261201_private_file_sharing.sql` | Le mode public permettait l’accès anonyme d’un fichier par son identifiant lorsque sa visibilité était publique. | Le mode public est supprimé ; les anciens fichiers deviennent privés. Le téléchargement anonyme par identifiant échoue et les liens restent accessibles avec leur jeton aléatoire, leur expiration et leurs limites. |
| Moyenne — corrigé | `php/folder_share_lookup.php`, `includes/FileManager.php` | L’autocomplétion peut révéler l’existence d’un pseudo à toute personne autorisée à gérer un partage. | Recherche limitée au préfixe du pseudo, à 10 résultats et 60 requêtes par session et par minute ; aucun email ni autre profil n’est renvoyé. |
| Moyenne — corrigé | `php/create_folder.php`, `includes/FileManager.php` | Le nouveau formulaire de création de dossier nécessitait une validation de droits et une protection contre les noms de chemin. | Endpoint POST avec CSRF, vérification des droits sur le dossier parent, refus des séparateurs et des noms `.`/`..`, réponses JSON sans détails PDO. |
| Faible — corrigé | `includes/Ui.php:15-16`, pages PHP (`index.php`, `auth/`, `php/`) | Le délimiteur PCRE de validation des ressources interprétait `/` comme la fin du motif, provoquant une erreur fatale ; un BOM sur les pages PHP envoyait aussi une sortie avant le démarrage de session. | Le motif utilise un délimiteur `~` compatible avec les slashs. Le BOM a été retiré des huit pages concernées et des tests de régression vérifient ces deux cas. |
| Faible — corrigé | `includes/SiteHeader.php`, `includes/AdminNavigation.php`, `includes/Ui.php`, `css/modern.css`, `js/theme.js` | La navigation mobile dépendait d’un `<details>` fermé sur desktop ; la version CSS ancienne pouvait rester en cache. | Boutons menu accessibles au clavier, mise en page mobile sous 992 px, lien d’administration commun et cache versionné selon `filemtime`.

## Risques résiduels et limites

- La CSP autorise encore `'unsafe-inline'` pour conserver les scripts et styles historiques. Cela augmente l’impact d’une éventuelle injection HTML. Une suppression complète nécessite de remplacer les gestionnaires d’événements inline et d’ajouter des nonces ou des scripts locaux.
- Le stockage reste dans `uploads/`, conformément au choix du propriétaire. La règle Apache bloque l’accès HTTP direct ; une configuration Nginx doit appliquer les refus équivalents, comme décrit dans le README.
- Les plages Cloudflare doivent être revérifiées lors de leurs mises à jour. CloudDrop n’utilise `CF-Connecting-IP` que si le pair réseau appartient à une plage Cloudflare reconnue.
- Les permissions du compte MySQL, le pare-feu qui protège l’adresse IP d’origine, les limites disque de l’hébergeur et la sauvegarde/restauration ne peuvent pas être vérifiés depuis le dépôt.
- Aucune limite de stockage globale de l’instance n’est ajoutée : il faut aussi surveiller l’espace disque du serveur. Le quota par compte de 100 Go peut être ajusté dans la configuration.

## Addendum — blobs opaques et avertissements de risque (15 décembre 2026)

Cette politique remplace les anciennes conclusions de cette revue sur la liste blanche d’extensions et le refus MIME. Elle s’applique à la branche `dev`.

### Modèle de menace et contrôles

- Tout upload est traité comme un blob opaque. Le serveur ne l’exécute pas, ne l’extrait pas, ne le décompresse pas et n’en parse pas le contenu. Fileinfo ne lit que les octets de tête pour fournir une métadonnée indicative ; une erreur de détection ou `application/octet-stream` ne rejette pas le fichier.
- Le stockage reste aléatoire, chiffré AES-256-GCM et hors du webroot. Les `.htaccess` racine et `uploads/` refusent l’accès HTTP direct ; les avatars conservent leur validation d’image dédiée.
- Les téléchargements privés et par lien utilisent toujours `application/octet-stream`, `attachment`, `nosniff`, CSP sandbox, CORP same-origin et `private, no-store`. Les aperçus exigent un couple MIME/extension cohérent et sont limités aux images raster, PDF, audio/vidéo courants et texte brut. HTML, SVG, XML, JS et XHTML ne sont pas prévisualisés.
- `risk_level` est une indication heuristique fondée sur le nom et le MIME détecté. Elle couvre scripts, exécutables, archives, macros Office, installateurs, raccourcis et formats actifs. Le niveau `normal` ne signifie pas que le fichier est sûr.
- Les personnes autres que le propriétaire doivent confirmer explicitement le téléchargement d’un fichier `elevated` avec un jeton de session CSRF à durée courte, lié au fichier et réutilisable pour les requêtes Range du même téléchargement. La personne qui crée un lien voit un avertissement de responsabilité. Le réglage admin qui bloque les liens vers ces fichiers est désactivé par défaut. Les administrateurs ne reçoivent ni contenu ni noms privés.
- L’activité enregistre le niveau de risque sans inclure le nom du fichier. Le SHA-256 du contenu clair est calculé dans le flux d’assemblage/chiffrement et est exposé dans les détails du fichier pour vérifier l’intégrité ; il ne certifie pas l’absence de comportement malveillant.
- La finalisation démarre après le dernier morceau dans un worker PHP CLI détaché. Le polling du navigateur relance le worker en cas de besoin ; aucun cron de finalisation n’est obligatoire. Les échecs conservent les morceaux et restent récupérables jusqu’à leur annulation ou expiration. Les uploads sont refusés si l’espace libre passe sous `UPLOAD_MIN_FREE_BYTES`, en plus des quotas réservés et limites de transferts.

### Risques résiduels

Les fichiers malveillants ne sont pas détectés par l’application puisqu’aucune analyse automatisée n’est effectuée. Un fichier `normal` peut aussi être trompeur, corrompu ou exploiter une vulnérabilité du logiciel du destinataire. L’émetteur doit avertir les destinataires et le destinataire ne doit ouvrir un fichier signalé que s’il fait confiance à son auteur. Le téléchargement forcé et les avertissements réduisent le risque d’exécution dans l’origine CloudDrop, mais ne rendent pas le contenu sûr après téléchargement.

La migration `config/migrations/20261215_upload_risk_sha.sql` ajoute `risk_level` et `sha256`, reclasse les entrées existantes selon leur extension enregistrée et copie l’empreinte historique disponible. `config/migrate_all.sql` inclut les mêmes changements. Les nouveaux uploads nécessitent PHP Intl pour normaliser les noms Unicode en NFC ; Fileinfo reste une métadonnée facultative.

## Harmonisations avant / après

| Élément | Avant | Après |
| --- | --- | --- |
| En-tête et pied de page | Navigation et liens répétés selon les pages. | `includes/SiteHeader.php` et `includes/SiteFooter.php` partagés. |
| Navigation d’administration | Sections entremêlées dans le contrôleur. | Vues séparées et navigation commune, adaptée aux petits écrans. |
| Tableaux admin | Colonnes et actions difficiles à utiliser sur téléphone. | Présentation en cartes sur mobile, tableau défilable sur écran large. |
| Accès aux dossiers | Pas de partage nominatif lecture/écriture homogène. | Une table et des contrôles serveur dédiés ; les droits s’étendent aux sous-dossiers. |
| Messages et sorties | Échappement et réponses JSON définis localement. | Échappement et flash centralisés par `Ui`, réponses JSON par `JsonResponse`. |
| Validation des uploads | Liste blanche d’extensions et correspondance MIME bloquante. | Tout contenu est accepté après validation stricte du nom ; MIME indicatif, niveau de risque et empreinte calculés en flux. |
| Téléchargements et aperçus | Le MIME pouvait provenir de la base et des types actifs pouvaient être prévisualisés. | Blobs servis en octet-stream forcé ; aperçus limités à des couples MIME/extension statiques et neutres. |

## Vérifications effectuées

- `php tests/upload-policy.test.php` : réussi sous PHP 8.5 avec Intl.
- `php -n -l` : syntaxe valide dans les 127 fichiers PHP suivis ou présents dans le dépôt.
- `node --check js/upload.js` et `git diff --check` : réussis.
- `node --test tests/static-contracts.test.mjs` : 34 tests sur 34 passent, incluant la politique d’upload, la neutralisation des réponses et l’absence de scanner externe.
- Le 15 décembre 2026, la migration additive `20261215_upload_risk_sha.sql` a été appliquée sur le serveur de production après confirmation que `mime_type` et `plain_sha256` existaient déjà. Les colonnes `risk_level` et `sha256` ont été vérifiées ; PHP 8.4 CLI y charge Intl. Aucun autre script de migration n’a été exécuté pendant ce déploiement.
- Les tests MySQL fonctionnels, le parcours navigateur et la vérification d’Intl dans le SAPI web restent à effectuer. Les contrôles PHP, Node et statiques listés ci-dessus ont été exécutés localement.

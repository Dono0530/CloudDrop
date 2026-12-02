# Revue de sécurité CloudDrop

Date : 2 décembre 2026
Périmètre : code PHP, JavaScript, CSS, SQL, règles Apache et documentation de la branche locale `fix/ui-retours`. Revue ciblée sur les changements de navigation, de partage nominatif, de sélection de dossiers et de confidentialité des fichiers.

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

Les contrôles d’accès anonymes aux fichiers ont été retirés : seuls un compte autorisé, un partage de dossier ou un jeton de lien valide permettent l’accès. La migration transforme les valeurs publiques existantes en valeurs privées avant de supprimer la colonne. Elle n’a pas été exécutée sur la base de production. L’exécution PHP/MySQL et les tests visuels post-correction restent à faire dans un environnement de test : PHP CLI, MySQL et un serveur local ne sont pas disponibles ici.

## Points repérés et corrections

| Niveau | Fichier(s) | Risque constaté | Correction |
| --- | --- | --- | --- |
| Élevée — corrigé | `includes/SiteControl.php:124-139` | Un compte administrateur banni pouvait garder ses privilèges dans sa session, car les bans étaient ignorés pour tous les administrateurs. | Le contrôle de ban s’applique désormais aux utilisateurs et administrateurs ; seul le compte `Dono0530` est exempté ; tout autre rôle `superadmin` en base est rétrogradé côté session. Le rôle est relu en base à chaque requête. |
| Moyenne — corrigé | `includes/UploadPolicy.php:83-109`, `php/upload_chunk.php:57-65, 203-208` | Les noms sans extension pouvaient contourner la liste d’extensions et accepter un type MIME inconnu. | Une extension autorisée est maintenant requise ; l’assemblage vérifie le MIME réel avec Fileinfo et refuse les incohérences. Les fichiers restent servis en pièce jointe lorsque leur type n’est pas prévu pour l’aperçu. |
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

## Harmonisations avant / après

| Élément | Avant | Après |
| --- | --- | --- |
| En-tête et pied de page | Navigation et liens répétés selon les pages. | `includes/SiteHeader.php` et `includes/SiteFooter.php` partagés. |
| Navigation d’administration | Sections entremêlées dans le contrôleur. | Vues séparées et navigation commune, adaptée aux petits écrans. |
| Tableaux admin | Colonnes et actions difficiles à utiliser sur téléphone. | Présentation en cartes sur mobile, tableau défilable sur écran large. |
| Accès aux dossiers | Pas de partage nominatif lecture/écriture homogène. | Une table et des contrôles serveur dédiés ; les droits s’étendent aux sous-dossiers. |
| Messages et sorties | Échappement et réponses JSON définis localement. | Échappement et flash centralisés par `Ui`, réponses JSON par `JsonResponse`. |
| Validation des uploads | Règles d’extensions et MIME dispersées. | Politique centralisée dans `UploadPolicy`, contrôle MIME après assemblage. |
| Téléchargements et aperçus | Vérifications de chemins et de plages différentes. | Chemins confinés à `uploads/`, réponses en flux, types risqués en pièce jointe et réponses Range bornées pour les fichiers authentifiés et les liens à jeton. |

## Vérifications effectuées

- node --test tests/static-contracts.test.mjs : 9 tests statiques passés, couvrant confidentialité, migration, CSRF, autocomplétion, jetons de partage, navigation et SRI.
- node --check : tous les fichiers JavaScript du dossier js/ ont passé l’analyse syntaxique.
- Les parcours navigateur post-correction n’ont pas été exécutés : aucun serveur PHP/MySQL local n’est disponible, et les changements ne sont pas déployés sur la production.
- Les deux fichiers JavaScript avaient également passé l’analyse syntaxique dans la revue précédente.
- Vérification statique des délimiteurs PHP : aucune accolade, parenthèse ou paire de crochets non équilibrée dans les 39 fichiers PHP.
- Vérification statique des règles CSS : accolades équilibrées et présence de styles mobiles pour les menus/tableaux d’administration.
- Les 12 pages HTML identifiées possèdent une balise viewport.
- Aucun accès direct aux paramètres GET/POST n’a été repéré dans une sortie HTML brute par le contrôle statique. La pagination et les journaux ont reçu un échappement supplémentaire.
- L’outil PHP CLI n’étant pas installé dans cet environnement, `php -l`, les migrations MySQL et les scénarios fonctionnels ne peuvent pas être exécutés ici. La checklist manuelle de mise en production figure dans le README.

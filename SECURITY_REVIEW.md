# Revue de sécurité CloudDrop

Date : 1 décembre 2026  
Périmètre : 53 fichiers PHP, JavaScript, CSS, SQL, Apache et documentation de la branche `dev`.

## Résultat

Les contrôles d’accès aux fichiers et dossiers, les droits de partage lecture/écriture, la protection du superadmin, les sessions, les formulaires CSRF, les téléversements par morceaux, les aperçus et les liens de partage ont été relus. Aucun accès public direct au stockage n’est prévu : les règles Apache bloquent `uploads/`, et les contrôleurs vérifient les droits et les chemins avant de servir un fichier.

Les corrections ci-dessous sont incluses dans cette branche. L’exécution de l’application et les tests PHP en environnement MySQL restent à effectuer sur l’hébergement : PHP CLI et une base de test ne sont pas disponibles ici.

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
| Élevée — corrigé | `php/upload_chunk.php:138-170`, `includes/FileManager.php`, `config/config.example.php` | Avec une inscription ouverte, des transferts répétés pouvaient remplir le disque malgré la limite de deux envois simultanés. | Quota cumulé de 100 Go par compte ; la taille de chaque transfert actif est réservée sous verrou par compte. L’écran d’upload affiche l’usage et l’espace restant. |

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
| Téléchargements et aperçus | Vérifications de chemins et de plages différentes. | Chemins confinés à `uploads/`, réponses en flux, types risqués en pièce jointe et réponses Range bornées pour les fichiers privés et les liens publics. |

## Vérifications effectuées

- Les deux fichiers JavaScript ont passé l’analyse syntaxique.
- Vérification statique des délimiteurs PHP : aucune accolade, parenthèse ou paire de crochets non équilibrée dans les 39 fichiers PHP.
- Vérification statique des règles CSS : accolades équilibrées et présence de styles mobiles pour les menus/tableaux d’administration.
- Les 12 pages HTML identifiées possèdent une balise viewport.
- Aucun accès direct aux paramètres GET/POST n’a été repéré dans une sortie HTML brute par le contrôle statique. La pagination et les journaux ont reçu un échappement supplémentaire.
- L’outil PHP CLI n’étant pas installé dans cet environnement, `php -l`, les migrations MySQL et les scénarios fonctionnels ne peuvent pas être exécutés ici. La checklist manuelle de mise en production figure dans le README.

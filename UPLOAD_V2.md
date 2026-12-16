# CloudDrop — Prompt de réalisation du moteur d’envoi V2

Tu es responsable du backend et des performances de CloudDrop. Travaille uniquement sur la branche upload. Avant toute modification, vérifie la branche, le diff et les changements intervenus depuis 455e82e. Conserve les fichiers existants, les formats de lecture, les droits et la reprise des transferts V1. Livre un changement testable par étape. N’active rien en production dans cette mission.

## 1. Établir le débit de référence

- Cartographie js/upload.js, php/upload*.php, includes/Upload*.php, CryptoManager, les tâches de purge et la configuration effective Apache/PHP et cloudflared. Vérifie le gestionnaire de session du SAPI web, les limites de corps, les délais, la capacité CPU, le disque et la liaison entrante.
- En préproduction isolée, chronomètre séparément SHA-256 navigateur, mise en attente, envoi réseau, attente de session et de verrous, lecture du corps, chiffrement, écriture, SQL, confirmation et finalisation. Utilise des identifiants de mesure aléatoires sans noms de fichiers, cookies, secrets ni contenu.
- Compare via Tunnel puis sur le réseau privé depuis un client autorisé, à fichier et conditions comparables. N’ouvre aucun port public. Mesure aussi la capacité réseau indépendante du code. Un test local seul ne suffit pas à attribuer un écart au tunnel.
- Utilise des fichiers synthétiques non compressibles de 100 Mio, 1 Gio et 10 Gio, trois essais par cas. Ajoute 100 Gio après contrôle du quota, des réservations et de la place pour les copies temporaires. Teste un puis plusieurs comptes, avec 1 puis 2 fichiers par compte. Rapporte médiane du débit utile, latence p95 des morceaux, temps jusqu’à disponibilité, mémoire, CPU, entrées-sorties, reprises et erreurs. Distingue Mbit/s et Mio/s.

## 2. Lever les blocages à faible risque

- Dans chaque route concernée, termine les contrôles d’identité, CSRF, expiration et régénération, copie les données de session utiles puis ferme la session PHP avant le traitement lourd si aucune écriture de session ne reste. Vérifie les requêtes simultanées et le changement d’identifiant. Conserve les verrous propres aux quotas, aux transferts et aux morceaux.
- Dans php/upload_chunk.php, remplace le balayage depuis zéro après chaque morceau par un suivi durable des index confirmés. Un index ne compte qu’une fois, même après double envoi. N’acquitte qu’après écriture durable et vérification. Prévois une réconciliation après interruption et un contrôle exhaustif unique avant publication.
- Mesure chaque changement isolément. Si les objectifs sont atteints, évite une réécriture plus coûteuse.

## 3. Construire la V2 locale derrière un indicateur désactivé

- Garde PHP pour les comptes et autorisations. Définis un contrat versionné initialisation, dépôt par index, état, reprise, annulation et finalisation. À l’initialisation, réserve atomiquement le quota et le disque, vérifie les droits du dossier et fixe la taille des morceaux pour toute la session. Retourne un identifiant opaque lié au compte et une date d’expiration.
- Accepte les morceaux hors ordre en flux binaire. Vérifie propriétaire, droits, état, taille, index, taille du dernier morceau et SHA-256. Un doublon identique doit réussir sans réécriture, un contenu différent au même index doit être refusé. Ne jamais stocker de temporaire en clair. Prévois un état de reprise paginé ou compact.
- Utilise une seule transition atomique vers la file de finalisation. Réemploie la validation, le chiffrement et la classification existants. Garantir une publication unique malgré les redémarrages et réessais. Revalide les autorisations avant publication. Garde la reprise 24 h et la purge des orphelins.
- Si les mesures révèlent une saturation des processus PHP, compare un service Go interne en streaming sur la même machine, derrière le tunnel. PHP émet des autorisations courtes, restreintes au transfert et renouvelables. Pas de clé maîtresse côté client. Vérifie la compatibilité cryptographique et la capacité CPU avant adoption.

## 4. Réguler le navigateur

- Commence à 8 Mio et deux requêtes. Compare 4, 8 et 12 Mio et des budgets de 1, 2 et 4 requêtes simultanées par utilisateur, partagés entre les fichiers. Ne passe à 16 ou 32 Mio qu’après vérification et ajustement documenté des limites de toutes les couches, en préproduction. Respecte la limite Cloudflare par requête.
- Prépare le hash du prochain morceau pendant l’envoi courant avec mémoire bornée. Augmente la concurrence si le débit progresse et réduis-la si la latence, les erreurs ou la charge augmentent. Respecte Retry-After, utilise une attente exponentielle avec aléa et une limite de tentatives. Ne relance pas à l’identique un 413. Distingue progression transmise, confirmée et finalisation.
- Ne modifie jamais la taille des morceaux en cours de reprise. Teste onglets concurrents, perte réseau, passage en arrière-plan, annulation, changement de fichier et reprise partielle.

## 5. Décider si le stockage externe est justifié

Si la liaison entrante est le plafond mesuré et si le stockage externe est accepté, propose un prototype distinct R2 multipart direct. Obtiens une décision explicite avant tout transfert externe. Décris coûts, localisation et cycle de vie, chiffrement avant envoi et gestion des clés, autorisations temporaires par partie, CORS limité, vérification des parties, abandon et nettoyage. À 100 Gio, 8 Mio donneraient 12 800 parties, au-delà de 10 000. Commence à 32 Mio, soit 3 200 parties avant surcoût cryptographique. Si les fichiers doivent revenir sur le disque local, chronomètre ce rapatriement séparément et inclus-le dans la disponibilité finale.

## 6. Valider et livrer

- Exécute les tests Node et PHP existants. Ajoute des tests d’intégration couvrant corruption, trous, doublons, quotas concurrents, disque plein, permissions retirées, redémarrage, double finalisation, purge et compatibilité V1. Compare le SHA-256 après téléchargement au fichier source.
- Vérifie que le nombre de lectures de métadonnées croît linéairement, que la mémoire reste bornée et que l’administration et la navigation restent réactives pendant les transferts. Compare V1/V2 sous charge identique. Vise au moins 80 % du débit utile mesuré sur le même trajet quand la liaison est le facteur limitant. Documente les écarts et les limites sans promettre un débit universel.
- Livre les mesures avant/après, les migrations additives, la documentation des paramètres et le retour arrière. Prévois un pilote limité à un compte test. En cas de régression, dirige les nouveaux envois vers V1, laisse terminer ceux déjà engagés sur V2 et conserve les données. Pousse uniquement sur upload, sans fusion ni déploiement de production.

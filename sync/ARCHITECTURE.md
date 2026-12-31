# Synchronisation CloudDrop · protocole v1

```mermaid
flowchart LR
  A[Agent A • notify + SQLite] -->|HTTPS • blocs manquants puis commit| T[Cloudflare Tunnel]
  B[Agent B • notify + SQLite] -->|HTTPS • file, blocs puis ACK| T
  W[Navigateur] -->|HTTPS • session| T
  T --> H[Apache]
  H -->|/profil#appareils| P[PHP • appareils et groupes]
  H -->|/sync/v1/| R[Axum • 127.0.0.1:8787]
  P --> D[(MySQL InnoDB)]
  R --> D
  K[Clé privée du service] --> R
```

## Décisions

1. Un groupe est un espace logique d’un compte, avec une sélection de PC. Un chemin absolu est choisi localement sur chaque PC, jamais imposé par le site. Pour plusieurs répertoires ou fichiers isolés, utiliser plusieurs groupes. Les appareils peuvent rester hors ligne. Le propriétaire peut partager les groupes de dossiers entre comptes.
2. La session PHP vérifiée crée un jeton par PC. Ce jeton aléatoire de 256 bits est montré une fois, seul son SHA-256 est stocké. Le service vérifie le compte, sa version de session, les suspensions et le groupe à chaque requête. Pas de mot de passe CloudDrop dans le client. Les clés API classiques restent indépendantes.
3. Le contenu est distinct des imports PHP et des liens P2P. Le service découpe logiquement les fichiers en blocs fixes de 4 Mio (le site configure 8 Mio pour ses imports). BLAKE3 sur chaque bloc brut et empreinte de la liste ordonnée avec la longueur. Un remplacement au milieu ne change que les blocs touchés. Une insertion peut décaler les blocs suivants. Ce n’est pas un delta à fenêtre glissante.
4. Blocs zstd stockés chiffrés par XChaCha20-Poly1305 dans MySQL, nonce aléatoire et identité du groupe et du bloc authentifiées. Le serveur lit le contenu pendant la vérification. Pas de chiffrement de bout en bout. Chemins et métadonnées visibles en base. Les BLOB évitent la désynchronisation entre les données, les références et la suppression d’un compte. Prévoir l’espace InnoDB, le journal et les sauvegardes. Limite de stockage dédiée par compte, distincte du quota PHP.
5. Le serveur conserve la dernière révision par chemin, y compris les suppressions (tombstones). Les modifications successives d’un chemin occupent une seule ligne par destinataire. Une suppression n’est émise que pour un fichier déjà connu. Les dossiers vides ne sont pas représentés.

## Modèle de données

```mermaid
erDiagram
    users ||--o{ sync_devices : possede
    users ||--o{ sync_groups : definit
    sync_devices ||--o{ sync_members : participe
    sync_groups ||--o{ sync_members : autorise
    sync_groups ||--o{ sync_invitations : propose
    sync_invitations ||--o{ sync_guests : accepte
    sync_guests ||--o{ pending_guest : attend
    sync_groups ||--o{ sync_entries : indexe
    sync_groups ||--o{ sync_blocks : stocke
    sync_members ||--o{ pending_sync : attend
    sync_entries ||--o{ pending_sync : cible
    sync_entries ||--o{ sync_refs : reference
    sync_blocks ||--o{ sync_refs : fournit
```

Les clés étrangères composites de `sync_members` imposent le même propriétaire aux deux extrémités. `sync_entries` porte une révision croissante par chemin et le manifeste ordonné. La table `sync_refs` ne garde qu’une référence par bloc distinct du fichier, même si son contenu se répète. Une référence empêche le nettoyage du bloc. `pending_sync` a pour clé le triplet groupe, appareil, entrée. La révision conditionne la suppression de la ligne à la réception de l’ACK.

## Agent, concurrence et reprise

Le premier parcours compare taille et date de modification avec les enregistrements SQLite en mode WAL. L’agent relit les fichiers modifiés et tous ceux signalés directement par le système. Un parcours des métadonnées reste nécessaire après un arrêt, une perte d’événements ou un changement de structure de répertoire. Une modification hors ligne qui conserve exactement taille et horodatage peut échapper à cet index.

En régime normal, `notify` déclenche le travail après une fenêtre de regroupement de 650 ms. La file distante est interrogée toutes les 30 secondes au repos et après une activité locale. Les erreurs retardent les essais de 2 à 120 secondes. Les opérations SQLite, BLAKE3 et zstd les plus coûteuses passent par le pool bloquant de Tokio. Un fichier utilise au plus trois transferts de blocs simultanés. Les groupes et chemins sont traités successivement pour borner la mémoire. Axum admet huit requêtes simultanées et renvoie HTTP 429 au-delà.

Le serveur accepte 16 384 blocs par fichier, soit 64 Gio au maximum, dans la limite du quota configuré. Le compte dispose par défaut de 10 Gio de blocs distincts, avec une réserve minimale de 4 Kio par bloc. Les blocs de versions remplacées consomment encore du quota jusqu’au prochain nettoyage admissible. Le quota ne garantit pas la disponibilité du disque. En réception, réserver de la place pour les blocs décompressés en cache et le fichier temporaire voisin de la destination. Le fichier final est installé après contrôle des blocs, puis l’état est enregistré et la révision acquittée. Les ACL, les dates de modification d’origine et les flux de données supplémentaires ne sont pas répliqués.

## Échanges sous /sync/v1

- GET /groups retourne les groupes autorisés et signale la présence de l’agent. POST /groups/{g}/status signale la fin du cycle ou une erreur générique.
- Publication : POST /groups/{g}/missing, PUT /groups/{g}/blocks/{hash} en parallèle avec zstd. Le serveur décompresse avec limite, vérifie le hash et garde chaque bloc indépendamment. Après une coupure, redemander les manquants. Les blocs non référencés peuvent être collectés après 24 h.
- POST /groups/{g}/commit sous verrou de groupe. Comparer la révision de base, valider la liste, enregistrer l’état, remplacer les références, retirer la tâche de l’émetteur et alimenter pending_sync pour les autres membres dans une transaction. Un rejeu identique renvoie l’état courant. Un conflit renvoie HTTP 409 avec la version courante. L’agent conserve les deux contenus divergents.
- GET /groups/{g}/pending puis GET /groups/{g}/blocks/{hash} pour les blocs absents. Vérification avant remplacement local, écriture de l’état SQLite puis POST /groups/{g}/ack. L’ACK ne retire que la révision livrée. Une version publiée pendant la réception reste en file. Les téléchargements interrompus réutilisent les blocs vérifiés.
- L’ajout d’un PC réinscrit les entrées actuelles sous le même verrou de groupe. La révocation retire ses accès et sa file, sans effacer les copies déjà reçues. La suppression d’un groupe supprime ses blocs et sa file côté serveur.

## Périmètre de confiance

Les dossiers partagés sont dédiés à des utilisateurs de confiance. Ne pas synchroniser de répertoire système, de démarrage, de profil entier ou d’exécutables lancés automatiquement. Interdire chemins absolus, remontées, noms réservés et liens symboliques. Le répertoire d’état local et les secrets restent hors des racines synchronisées. HTTPS en façade, service lié à la boucle locale uniquement. Les journaux n’incluent ni Bearer ni contenu.

## Invitations et autorisations 1.1

Le propriétaire invite par pseudo ou adresse vérifiée. Le destinataire accepte sur le site ou dans le client, puis choisit ses PC et le chemin sur chaque PC. Les groupes limités à un seul fichier restent personnels. Les tables sync_members et pending_sync conservent leurs contraintes. Les clés étrangères de sync_guests lient chaque appareil au compte invité et à son invitation. La révocation supprime les associations et pending_guest en cascade. Les fichiers déjà reçus restent locaux.

Le service vérifie le statut accepté et le droit d’écriture lors du PUT et du commit sous verrou de groupe. Le quota utilise le propriétaire du groupe. Les deux files sont alimentées dans la transaction du commit. Le champ facultatif read_only est omis pour les appareils en écriture. Une édition locale en lecture seule est sauvegardée sous un nom .clouddrop-conflit-* puis la version connue est reconstruite. Utiliser un dossier vide pour la première réception.

Le profil Windows est chiffré par DPAPI. Le jeton appareil reste valide tant que la ligne existe et que session_version correspond. Le code de connexion navigateur a une durée de 90 secondes. La restauration retente un 401 une fois et conserve le profil lors des erreurs transitoires. Seule la réponse explicite device_revoked invalide localement la session en dehors de la déconnexion volontaire.

Le superviseur Windows relance le moteur après sortie ou 15 minutes sans activité signalée. Le délai double de 2 à 120 secondes. La surveillance est réarmée après perte d’événements et toutes les 15 minutes. sync.log et sync.log.1 dans le répertoire d’état enregistrent les erreurs de cycle et les reprises au format JSON sans secrets.

## Notifications de synchronisation 1.2

Après un cycle, le client attend au maximum 22 secondes sur GET /sync/v1/groups/changes avec les identifiants des groupes locaux. Cette attente authentifiée ne réserve ni connexion SQL ni emplacement de transfert. Le serveur s’abonne avant de consulter les files de l’appareil. Après validation d’une transaction, un signal Tokio réveille les abonnés du groupe pour vérifier la file. Seule la présence d’une révision pour cet appareil écourte l’attente. Les anciennes versions continuent à consulter les files normalement. Un événement notify interrompt l’attente et regroupe les écritures pendant 100 ms. La file SQL reste la référence après une coupure ou un redémarrage. Le signal est interne au processus Rust, une instance par base est prévue.

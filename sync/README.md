# CloudDrop Sync

CloudDrop Sync garde une copie locale d’un dossier ou d’un fichier sur plusieurs PC. Les PC n’ont pas besoin d’être en ligne au même moment. La version Windows propose une [interface graphique](desktop/README.md). La procédure ci-dessous concerne le client en ligne de commande.

- [Architecture, flux et règles de conflit](ARCHITECTURE.md)
- [Migration MySQL](../config/migrations/20261229_sync.sql)
- [Compilation, Apache, OpenRC, Cloudflare Tunnel et démarrage Windows](deploy/README.md)
- [Exemple de configuration](deploy/agent.example.json)

## Premier essai avec deux PC

1. Installer le service et la migration sur une instance de test. Vérifier la route HTTPS puis se connecter à CloudDrop. Ouvrir **Synchronisation**.
2. Associer **Bureau** et **Portable**. Sur chacun, conserver sa propre clé dans le dossier privé indiqué dans le guide. Toute personne possédant cette clé a accès aux contenus des groupes de cet appareil.
3. Créer le groupe **Projets**, sélectionner les deux PC, laisser le champ de fichier vide. Pour limiter un groupe à un seul fichier, préciser le nom exact, extension comprise. Sur chaque PC, sélectionner son appareil dans **Configurer l’agent** puis saisir le chemin local. Chaque appareil peut utiliser un disque et une lettre différents.
4. Télécharger un fichier de configuration par PC. La page génère le JSON dans le navigateur. Les chemins absolus ne sont pas transmis à CloudDrop. Enregistrer le JSON à côté de la clé, hors de la racine synchronisée.
5. Commencer avec deux dossiers de démonstration vides. Créer un fichier sur Bureau. Lancer `agent --config config.json once` sur Bureau et actualiser la page. Portable doit avoir un élément en attente. Lancer la même commande sur Portable. Comparer les deux fichiers et actualiser la page.
6. Lancer `agent --config config.json run` sur chaque PC pour la surveillance continue. Après modification des groupes, exporter les nouvelles configurations et redémarrer les agents. Le serveur révoque immédiatement les accès aux nouvelles requêtes.

## Fonctionnement quotidien

Le statut **Synchronisé** décrit le dernier cycle déclaré sans erreur et une file vide. Il ne garantit pas qu’un PC hors ligne n’a pas de modification locale. **En attente** correspond au premier cycle ou au nombre de chemins à livrer. En cas d’**Erreur**, consulter les messages du terminal de l’agent. Un appareil sans signal depuis 100 secondes apparaît hors ligne. Pendant un transfert très long, la mise à jour de présence peut être retardée.

En cas d’édition concurrente, le fichier courant du serveur prend le nom normal. Les octets de la version locale divergente sont conservés à côté dans `.clouddrop-conflit-*`. Le terminal indique les deux chemins. Pour réintégrer une version, comparer puis copier le bon contenu dans le fichier normal. Les suppressions reçues déplacent les copies locales inchangées vers `.clouddrop-corbeille-*`. Ces sauvegardes locales ne sont pas purgées automatiquement et ne sont pas retransmises.

Une suppression locale d’un fichier connu est transmise. Une édition distante concurrente à une suppression locale rétablit le fichier modifié. Un renommage est traité comme une suppression et une création. Ne pas déplacer ou vider une racine pendant le fonctionnement. Conserver des sauvegardes indépendantes. Les noms réservés, liens, jonctions, entrées `.git` et préfixes `.clouddrop-` sont exclus. Les chemins doivent être UTF-8 et portables entre les PC. Les noms qui ne diffèrent que par la casse ne sont pas pris en charge.

Chaque dossier complet a une racine dédiée. Plusieurs groupes limités à des noms de fichiers différents peuvent utiliser le même dossier parent. Les racines imbriquées sont refusées. L’état SQLite associe le serveur, la clé, le groupe et le chemin. Pour remplacer un PC, sauvegarder les dossiers, créer une nouvelle identité avec un nouvel état et l’ajouter au groupe. Pour reconstruire la file de tous les membres utiliser **Remettre en file**. Ne pas utiliser cette commande comme restauration d’une ancienne version.

## Vérification en développement

Depuis `sync/`, exécuter `cargo test --locked --workspace` et `cargo build --locked --workspace`. Les tests d’intégration nécessitent une base jetable sur 127.0.0.1 dont le nom se termine par `_test`, le schéma principal et les migrations 20261229_sync.sql et 20261230_sync_guests.sql. Définir `DATABASE_URL` vers cette base et utiliser une clé temporaire distincte de 32 octets en hexadécimal via `SYNC_KEY_FILE`. Démarrer `target/debug/serveur` avec `SYNC_REQUIRE_EMAIL=1`. Les tests créent des comptes aléatoires puis les suppriment. Le compte SQL de test doit pouvoir gérer ces données.

Dans le même environnement, avec Python 3, les paquets `blake3` et `zstandard`, le client MariaDB et PHP avec PDO MySQL, lancer les commandes suivantes. Définir `SYNC_AGENT` au chemin absolu de l’agent et `MARIADB` au chemin du client SQL si nécessaire. Pour un port personnalisé, utiliser le même numéro dans `SYNC_LISTEN` et `SYNC_TEST_PORT`.

```sh
python tests/server.py
python tests/agents.py
php tests/web.php
```

Le test de reprise tronque une réponse locale puis redémarre le processus de réception. Il vérifie que le bloc déjà vérifié n’est pas téléchargé une deuxième fois. La suite historique du site se lance depuis la racine avec `node --test tests/*.test.mjs`.

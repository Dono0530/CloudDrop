# Déployer CloudDrop Sync

Le site PHP gère les appareils sur `/profil#appareils`. Apache relaie uniquement `/sync/v1/` au service Rust qui écoute sur la boucle locale du même conteneur. Les PC établissent uniquement des connexions HTTPS sortantes. Lire [l'architecture](../ARCHITECTURE.md) avant de sélectionner des données importantes.

## 1. Construire les binaires

Utiliser le même commit pour PHP, la migration SQL, les deux binaires et `sync/Cargo.lock`. Pour un petit LXC, compiler sur une autre machine Alpine de même version et architecture. Garder les répertoires de compilation, secrets et journaux hors du site publié. Les commandes partent de la racine du dépôt.

```sh
# Une fois, sur la machine de compilation, avec les droits d'administration
apk add build-base pkgconf cargo rust ca-certificates

# Sous un compte ordinaire
cd sync
rustc --version
cargo test --locked --workspace
cargo build --locked --release -p serveur
sha256sum target/release/serveur
ldd target/release/serveur
```

Si la distribution fournit un Rust trop ancien pour les dépendances verrouillées, utiliser une chaîne stable musl récente sur le constructeur. En cas de RAM limitée, ajouter `-j 1` aux commandes Cargo. Un binaire entièrement statique peut être signalé comme tel par `ldd`. Installer sur la cible les éventuelles bibliothèques d'exécution indiquées. Transférer le binaire via SSH vers un répertoire privé hors site, vérifier son SHA-256 avant installation et garder la version précédente pour le retour arrière.

## 2. Base CloudDrop et capacité

Utiliser d'abord une copie de test. Vérifier la présence de `users.session_version`, des champs de vérification d'adresse et de bannissement, de `oauth_accounts` et de `site_settings`. Le compte migrateur doit pouvoir créer les tables et leurs clés étrangères. Le service Rust n'effectue aucune migration. Les exemples utilisent la base `clouddrop`, MariaDB local en TCP sur 127.0.0.1 et un accès administrateur via socket. Adapter au nom, au port et au mode d'authentification réels. Avec MySQL, employer ses clients équivalents.

```sh
umask 077
# Utiliser un volume de sauvegarde distinct, privé et suffisamment grand
backup="/mnt/backups/clouddrop-$(date +%Y%m%d-%H%M%S).sql"
mariadb-dump --single-transaction --quick --hex-blob --max-allowed-packet=64M clouddrop > "$backup"
# Vérifier le succès et tester la restauration sur une base isolée avant la migration
mariadb clouddrop < config/migrations/20261229_sync.sql
mariadb clouddrop -e "SELECT @@datadir, @@max_allowed_packet, @@max_connections, UTC_TIMESTAMP()"
```

Le répertoire de données MySQL reçoit les blocs, même si les imports PHP sont sur un autre disque. Vérifier l'espace libre sur le volume réel, les journaux de transactions et la capacité des sauvegardes. Prévoir une marge pour les nouvelles versions et les blocs en cours d'envoi. Le quota par compte est indépendant des imports PHP et vaut 10 Gio par défaut. Les blocs de 4 Mio sont dédupliqués par groupe et comptés avant compression avec un minimum de 4 Kio chacun. Les blocs non référencés de plus de 24 h sont candidats au nettoyage horaire. Les chemins et métadonnées restent lisibles en base.

Prévoir `max_allowed_packet=64M` dans la section `[mysqld]` si la limite existante est insuffisante. Ne pas réduire une valeur supérieure. Prévoir jusqu'à 12 connexions par instance en plus du trafic PHP et des sauvegardes. Vérifier que les horloges et les échéances de bannissement sont cohérentes avec UTC. Appliquer les changements SQL nécessitant un redémarrage en maintenance, puis vérifier les valeurs depuis une nouvelle connexion.

Créer un compte SQL dédié `'cdsync'@'127.0.0.1'` avec un secret aléatoire unique dans le gestionnaire de secrets de l'hébergeur. Ne pas réutiliser le mot de passe PHP. Le compte du site doit aussi disposer des droits de gestion des appareils, groupes et membres et de mise en file pour les nouvelles tables. Pour le serveur Rust, commencer avec ces droits ciblés.

```sql
GRANT SELECT (id, session_version, is_banned, banned_until, email, email_verified_at)
  ON clouddrop.users TO 'cdsync'@'127.0.0.1';
GRANT SELECT (user_id, provider, email, email_verified)
  ON clouddrop.oauth_accounts TO 'cdsync'@'127.0.0.1';
GRANT SELECT (setting_key, setting_value)
  ON clouddrop.site_settings TO 'cdsync'@'127.0.0.1';
GRANT SELECT, UPDATE (last_seen) ON clouddrop.sync_devices TO 'cdsync'@'127.0.0.1';
GRANT SELECT ON clouddrop.sync_groups TO 'cdsync'@'127.0.0.1';
GRANT SELECT, UPDATE (last_sync, last_error) ON clouddrop.sync_members TO 'cdsync'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON clouddrop.sync_entries TO 'cdsync'@'127.0.0.1';
GRANT SELECT, INSERT, DELETE ON clouddrop.sync_refs TO 'cdsync'@'127.0.0.1';
GRANT SELECT, INSERT, DELETE ON clouddrop.sync_blocks TO 'cdsync'@'127.0.0.1';
GRANT SELECT, INSERT, DELETE ON clouddrop.pending_sync TO 'cdsync'@'127.0.0.1';
```

Tester une publication complète avec le compte réel. Pour les moteurs imposant un droit d'écriture sur les tables verrouillées par [SELECT FOR UPDATE](https://dev.mysql.com/doc/refman/8.4/en/innodb-locking-reads.html), notamment MySQL 8.4, ajouter `GRANT UPDATE (name) ON clouddrop.sync_groups TO 'cdsync'@'127.0.0.1';` et contrôler le verrouillage. Aucun droit d'écriture sur les comptes CloudDrop ni privilège global n'est prévu.

## 3. Installer le service Alpine

Sur l'hôte Apache, comme administrateur, depuis la racine du dépôt déployé. Les commandes de création d'utilisateur et de clé sont réservées à la première installation. Pour une mise à jour, arrêter le service, remplacer le binaire et conserver la configuration et la clé.

```sh
apk add openssl ca-certificates curl
addgroup -S cdsync
adduser -S -D -H -s /sbin/nologin -G cdsync cdsync
mkdir -p /var/empty /usr/local/bin
install -d -o root -g cdsync -m 0750 /etc/clouddrop-sync
install -m 0755 /root/build/serveur /usr/local/bin/clouddrop-sync
install -m 0755 sync/deploy/clouddrop-sync.initd /etc/init.d/clouddrop-sync
install -m 0600 sync/deploy/clouddrop-sync.confd /etc/conf.d/clouddrop-sync

# Arrêt immédiat si le fichier de clé existe déjà
key=/etc/clouddrop-sync/blocks.key
(umask 077 && set -C && openssl rand -hex 32 > "$key") || exit 1
chown root:cdsync "$key"
chmod 0640 "$key"
```

La clé de 32 octets encodée en hexadécimal est propre au service. Ne jamais utiliser la clé des uploads PHP ou la clé d'un PC. Garder une copie chiffrée hors machine, séparée des sauvegardes de la base. Restaurer la clé correspondant aux blocs. Son remplacement direct rendrait les blocs existants illisibles. Tester une restauration complète avec téléchargement et vérification des données avant de confier des fichiers au service.

Éditer `/etc/conf.d/clouddrop-sync` comme root. Ce fichier est interprété par OpenRC. Encoder les caractères réservés du mot de passe dans `DATABASE_URL` selon les règles d'une URL. Conserver les apostrophes autour de la valeur. Ajuster `SYNC_QUOTA_BYTES` à la capacité réelle. Laisser `SYNC_REQUIRE_EMAIL=1` pour imposer les adresses vérifiées. Choisir `0` seulement si la politique du site permet les comptes sans vérification. Vérifier les fins de ligne LF des fichiers Alpine.

```sh
rc-service clouddrop-sync start
rc-service clouddrop-sync status
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8787/sync/v1/groups
# Un appel sans jeton doit répondre 401
rc-update add clouddrop-sync default
```

Le [service OpenRC](https://github.com/OpenRC/openrc/blob/master/service-script-guide.md) lance le binaire sous `cdsync` et borne les redémarrages. Contrôler `/var/log/clouddrop-sync.log`, restreindre son accès et configurer sa rotation. Un service affiché comme démarré mais inaccessible nécessite une vérification des droits SQL, de la clé et de l'adresse d'écoute.

## 4. Apache et Cloudflare Tunnel

Activer `mod_proxy` et `mod_proxy_http` sur Apache 2.4. Sur Alpine, vérifier le paquet `apache2-proxy` et le chargement effectif des modules avec `httpd -M`. Installer [le fragment](apache-sync.conf) hors du répertoire des inclusions globales et l'inclure **uniquement dans le VirtualHost CloudDrop** avant les règles [ProxyPass](https://httpd.apache.org/docs/2.4/mod/mod_proxy.html) plus générales.

```sh
install -m 0644 sync/deploy/apache-sync.conf /etc/apache2/clouddrop-sync.conf
```

```apache
Include /etc/apache2/clouddrop-sync.conf
```

Ne pas ajouter de proxy pour `/sync/` entier. Conserver le refus des chemins de sources dans le `.htaccess` racine, avec les réécritures autorisées. Le proxy transmet `Authorization: Bearer …` à Axum. Aucune règle d'authentification Apache ou de réécriture d'en-tête ne doit le consommer. Ne jamais le journaliser. La limite du corps sur ce seul préfixe est de 4 Mio + 64 Kio.

```sh
httpd -t && rc-service apache2 reload
host=clouddrop.dono0530.online
for p in sync/v1/groups sync/Cargo.toml sync/serveur/src/main.rs sync/deploy/Install-Agent.ps1; do
    curl -sS --max-time 10 -o /dev/null -w "%{http_code} $p\n" -H "Host: $host" "http://127.0.0.1/$p"
    curl -sS --max-time 10 -o /dev/null -w "%{http_code} $p\n" "https://$host/$p"
done
```

Adapter l'URL locale au port du VirtualHost. Résultats attendus pour chaque chemin sur les deux origines, dans l'ordre, 401 puis trois refus 403 ou 404. Vérifier aussi la page `/profil#appareils` avec une session PHP. En cas de divergence, suspendre l'ouverture aux PC et corriger le routage ou les règles d'accès.

Conserver le DNS et la route existante du tunnel vers Apache. Aucun port public supplémentaire ni accès direct du tunnel à 8787 ou MySQL. Pour `/sync/v1/*`, éviter toute mise en cache, redirection, transformation de corps ou demande interactive. Conserver les contrôles d'accès compatibles et prévoir le débit des requêtes GET, PUT et POST. Si une politique Cloudflare Access impose une page de connexion, l'agent actuel ne sait pas la franchir. Résoudre cette incompatibilité dans la politique de l'hébergeur avant d'activer la synchronisation.

## 5. Agent Windows

Construire sur Windows avec Rust stable et la chaîne C correspondante, par exemple MSVC avec les outils C++ et le SDK Windows. Depuis la racine du dépôt, sous le compte de l'utilisateur concerné, installer dans un dossier privé extérieur aux racines synchronisées.

```powershell
cargo build --locked --release --manifest-path .\sync\Cargo.toml -p agent
if ($LASTEXITCODE -ne 0) { throw 'Échec de compilation' }
$base = Join-Path $env:LOCALAPPDATA 'CloudDropSync'
New-Item -ItemType Directory -Force -Path $base
$agent = Join-Path $base 'agent.exe'
$config = Join-Path $base 'config.json'
Copy-Item -LiteralPath .\sync\target\release\agent.exe -Destination $agent
```

Dans **Synchronisation**, lier un appareil différent par PC et choisir ses groupes. Enregistrer le jeton montré une seule fois dans un fichier texte UTF-8 privé nommé `device.key` sous `$base`. Dans **Configurer l’agent**, renseigner le chemin complet de `$base`, puis placer le fichier téléchargé dans `$config`. On peut aussi adapter [agent.example.json](agent.example.json). Seuls le compte Windows concerné et les administrateurs autorisés doivent pouvoir lire le jeton et modifier l'exécutable, la configuration ou le répertoire d'état. Vérifier les ACL dans les propriétés de sécurité du dossier. Ne jamais passer le jeton sur la ligne de commande.

Renseigner l'origine HTTPS seule, des chemins absolus et les vrais numéros de groupe. Pour un groupe limité à un fichier, indiquer son répertoire parent dans `root`. Créer les dossiers au préalable. Éviter les dossiers imbriqués, les jonctions, les volumes amovibles, les chemins système et les emplacements partagés avec un autre logiciel de synchronisation. `state_dir` héberge SQLite et les blocs temporaires décompressés. Lui réserver de l'espace sur un volume privé.

```powershell
& $agent --config $config groups
# Vérifier d'abord les groupes et tester avec deux dossiers de démonstration
& $agent --config $config once
```

La commande `groups` doit afficher les groupes autorisés via HTTPS. `once` modifie réellement les fichiers. Tester la publication depuis A avec B arrêté puis lancer B et comparer les empreintes avec `Get-FileHash`. Couper et reprendre la connexion sur un fichier de plusieurs blocs. Vérifier la file sur le site et provoquer un conflit avec deux modifications locales avant la reconnexion.

Pour le démarrage à l'ouverture de session, utiliser Windows PowerShell et le module ScheduledTasks. Le script enregistre une tâche avec les droits limités du compte courant et des chemins absolus. La tâche est liée à la session interactive et son action appelle directement l'agent. Le compte doit pouvoir enregistrer une tâche locale. Si l'ordinateur est administré, faire valider ce droit par l'administrateur.

```powershell
.\sync\deploy\Install-Agent.ps1 -Agent $agent -Config $config -WhatIf
.\sync\deploy\Install-Agent.ps1 -Agent $agent -Config $config
$task = 'CloudDropSync-' + [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
Start-ScheduledTask -TaskName $task
Get-ScheduledTask -TaskName $task
```

La [configuration de la tâche](https://learn.microsoft.com/en-us/powershell/module/scheduledtasks/new-scheduledtasksettingsset) évite le lancement de plusieurs instances et la limite de durée par défaut. Une console peut être visible selon la session. Pour diagnostiquer, arrêter la tâche et lancer `& $agent --config $config run` dans un terminal. Quitter avec Ctrl+C. L'agent refuse un état déjà lié à un autre serveur, jeton, groupe ou dossier. Après changement d'identité, conserver l'ancien état à part et préparer un nouveau répertoire d'état après sauvegarde des fichiers.

## 6. Arrêt et désinstallation

1. Sur chaque PC, attendre la fin des transferts et arrêter la tâche. Utiliser le nom `$task` calculé ci-dessus, puis `Stop-ScheduledTask -TaskName $task` et `Unregister-ScheduledTask -TaskName $task`. Révoquer l'appareil depuis le site et supprimer son fichier de jeton. Garder les documents et les éventuelles copies de conflit. Après contrôle des sauvegardes, retirer le binaire, la configuration et l'état local devenu inutile.
2. Sur le serveur, faire une dernière sauvegarde, retirer l'inclusion Apache, vérifier avec `httpd -t` et recharger Apache. Exécuter `rc-service clouddrop-sync stop` puis `rc-update del clouddrop-sync default`. Désactiver l'interface en redéployant la version PHP antérieure si nécessaire.
3. Pour un retour arrière temporaire, conserver les tables, la configuration et la clé. Pour une désinstallation définitive, révoquer le compte SQL dédié, retirer les fichiers installés et le compte système après vérification de leur usage exclusif. Conserver les sauvegardes avec leur clé séparée. Toute suppression de groupe ou des tables de synchronisation efface les blocs correspondants et requiert une décision explicite de l'exploitant.

## Mise à jour vers 1.1.0

Sauvegarder la base et conserver la clé de blocs. Appliquer la migration additive après la migration initiale, puis les droits suivants avant de basculer le service Rust et PHP ensemble. Le compte du site doit pouvoir lire et modifier les trois nouvelles tables.

```sh
mariadb clouddrop < config/migrations/20261230_sync_guests.sql
```

```sql
GRANT SELECT ON clouddrop.sync_invitations TO 'cdsync'@'127.0.0.1';
GRANT SELECT, UPDATE (last_sync,last_error) ON clouddrop.sync_guests TO 'cdsync'@'127.0.0.1';
GRANT SELECT, INSERT, DELETE ON clouddrop.pending_guest TO 'cdsync'@'127.0.0.1';
```

Compiler sur Alpine comme indiqué en section 1. Arrêter clouddrop-sync, installer le binaire et les sources PHP de la même révision, puis démarrer le service. Vérifier la file d’un appareil de test et les droits des invités. Publier ensuite le paquet signé selon [la procédure Windows](../desktop/README.md). En cas de retour arrière, arrêter les écritures invitées et rétablir les deux composants ensemble. Remettre les groupes en file après restauration.

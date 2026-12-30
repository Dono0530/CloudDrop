# CloudDrop pour Windows

Installer CloudDrop-Setup.exe depuis /php/windows.php. Quitter une éventuelle version portable depuis le menu de la zone de notification avant l’installation. Le binaire contient la fenêtre egui, l’agent Rust et le client WebRTC.

## Connexion et arrière-plan

1. Cliquer sur « Continuer avec CloudDrop ». Le navigateur par défaut ouvre le site HTTPS. Se connecter ou créer un compte si nécessaire et cliquer sur « Autoriser ce PC ».
2. Choisir « Ajouter un dossier », puis « Synchroniser sur ce PC » sur le deuxième ordinateur. Choisir de préférence un dossier vide pour la première réception. Modifications et suppressions sont bidirectionnelles.
3. Fermer la fenêtre pour laisser la synchro active. Cliquer sur l’icône près de l’horloge ou relancer le programme pour rouvrir la fenêtre. Un clic droit donne accès à la pause et à la fermeture complète.
4. Le lancement automatique après association utilise la valeur CloudDrop de HKCU\Software\Microsoft\Windows\CurrentVersion\Run avec --background. Décocher l’option dans Compte pour la désactiver. La déconnexion retire cette valeur et révoque l’appareil.

Le navigateur renvoie un code à usage unique vers 127.0.0.1 sur un port aléatoire. Seul le processus ayant créé le défi peut l’échanger (90 secondes). Le profil est chiffré par Windows DPAPI dans %LOCALAPPDATA%\CloudDropNative. Une ancienne association par courriel doit être renouvelée et les dossiers resélectionnés.

## Services

Déployer php/desktop.php, php/desktop_login.php, includes/DesktopCloud.php et index.php ensemble avec le service sync/v1 et les migrations existantes. Aucune nouvelle table. Les imports utilisent le moteur Go du serveur, la taille CHUNK_SIZE et les règles FileManager. L’API accepte les anciennes sessions uniquement pour les fonctions de synchronisation. Les opérations sensibles du compte restent sur /profil. Le client ne contient pas la console d’administration.

Les transferts directs utilisent les salles PHP et WebRTC. Les pairs voient leurs IP et le client utilise stun:stun.cloudflare.com:3478. Un lien permet quatre demandes pendant 15 minutes. Limite de 256 Mio. L’aperçu local accepte les images jusqu’à 8 Mio et le texte UTF-8 jusqu’à 1 Mio.

Les tests Rust standard s’exécutent avec `cargo test --release -p agent --features native`. Le test ignoré local_webrtc_transfer nécessite un serveur PHP de test sur 127.0.0.1:19835 et une session temporaire de test CLOUDDROP_TEST_SESSION. Ne jamais utiliser de session réelle pour ce test.

## Diffuser une mise à jour Windows

1. Sur le PC de signature, utiliser PowerShell 7, Rust x64 Windows avec windres (GNU) ou rc.exe (MSVC), et Inno Setup 6.7.3. Incrémenter version.txt au format majeur.mineur.correctif. Une version publiée est immuable.
2. Depuis sync, exécuter `./desktop/package.ps1 -ISCC "chemin/ISCC.exe" -OutputDirectory "chemin/sortie"`. La signature RSA SHA-256 utilise la clé CNG utilisateur non exportable CloudDrop.Windows.Update.v1. Le client contient uniquement la clé publique update-public.der. La perte du profil de signature impose une nouvelle installation manuelle avec la nouvelle clé. Ne pas initialiser une autre clé pour signer une mise à jour existante.
3. Déposer CloudDrop-Setup.exe sous /mnt/clouddrop_data/windows/CloudDrop-X.Y.Z.exe et windows.json sous windows.json.new avec accès en lecture pour Apache. Vérifier les SHA-256 et renommer le manifeste en windows.json sur le même disque pour activer la version. Vérifier /php/windows.php et /php/windows.php?manifest=1 en HTTPS.
4. La version installée vérifie au lancement puis toutes les six heures. Un échec entraîne un nouvel essai après 30 minutes. Le client vérifie la signature et la taille, télécharge en arrière-plan et vérifie le SHA-256. Au prochain lancement complet, il vérifie à nouveau le fichier puis démarre l’installation silencieuse. Fermer la fenêtre masque le client. Pour appliquer immédiatement une mise à jour déjà téléchargée, quitter depuis le menu du nuage puis relancer.

La signature du manifeste ne remplace pas Authenticode. Les ressources embarquées utilisent la police Bootstrap Icons du site, convertie de WOFF2 en TTF, sous la licence incluse dans l’installation. icon.ps1 utilise resvg-py uniquement lors de la régénération des images à partir de stack.svg et folder.svg du site.

## Version 1.2.0

Dans Paramètres, choisir le lancement avec Windows et le comportement de fermeture. Les limites en Kio/s concernent les blocs compressés de la synchronisation, cumulés par direction pour ce PC. Zéro désactive la limite. Le minimum actif est de 64 Kio/s. Appliquer relance le moteur et conserve son index. Les transferts directs WebRTC et les imports manuels ont leurs propres connexions.

Une suppression distante d’un fichier inchangé utilise la Corbeille Windows. Les modifications concurrentes restent dans une copie de conflit. Les anciennes copies locales de corbeille restent intactes. L’autocomplétion des invitations propose six pseudos au plus après deux caractères. Pour inviter par e-mail, saisir l’adresse complète.

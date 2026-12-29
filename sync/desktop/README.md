# CloudDrop pour Windows

Depuis sync, exécuter `cargo build --locked --release -p agent --features native` avec la chaîne Rust Windows et son éditeur de liens. Copier target/release/agent.exe sous le nom CloudDrop.exe dans un emplacement stable. Le binaire contient la fenêtre egui, l’agent Rust et le client WebRTC.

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

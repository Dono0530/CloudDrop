# CloudDrop Sync pour Windows

Depuis sync, avec Rust stable MSVC, les outils C++ Visual Studio et le SDK Windows, exécuter `cargo build --locked --release -p agent --features native`. Distribuer le binaire de target/release sous le nom CloudDrop-Sync.exe. Lancer sans arguments pour ouvrir la fenêtre Rust egui.

1. Sur chaque PC, saisir la même adresse vérifiée CloudDrop puis le code reçu par courriel.
2. Sur le premier PC, choisir « Ajouter un dossier » et confirmer.
3. Sur le second, cliquer sur « Actualiser » puis « Synchroniser sur ce PC » et choisir de préférence un dossier vide.
4. Réduire la fenêtre pour garder la synchronisation active. Fermer la fenêtre arrête le client.

La session est protégée par Windows DPAPI dans %LOCALAPPDATA%\CloudDropNative. Le client utilise le service HTTPS CloudDrop, php/desktop.php et le serveur Rust sync/v1. La messagerie du site doit être active.

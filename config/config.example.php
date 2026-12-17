<?php
/**
 * CONFIGURATION - CloudDrop
 * Copiez ce fichier en config.php et remplissez vos paramètres
 */

// Empêcher l'accès direct
defined('ABSPATH') || define('ABSPATH', dirname(__DIR__) . '/');

// ── BASE DE DONNÉES ──────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'clouddrop');
define('DB_CHARSET', 'utf8mb4');
define('APP_DEBUG', false); // Afficher les erreurs uniquement dans un environnement local

// ── CLOUDFLARE TURNSTILE ───────────────────────────────────────
define('TURNSTILE_ENABLED', true);
define('TURNSTILE_SITE_KEY', 'public_key');
define('TURNSTILE_SECRET_KEY', 'private_key');

// ── CONNEXION GOOGLE (OpenID Connect) ────────────────────────────
// Laissez les valeurs vides jusqu'à la création d'un client OAuth Web dans Google Cloud Console.
define('GOOGLE_OAUTH_CLIENT_ID', '');
define('GOOGLE_OAUTH_CLIENT_SECRET', '');
define('GOOGLE_OAUTH_REDIRECT_URI', 'https://clouddrop.dono0530.online/auth/google_callback.php');


// E-mails transactionnels via Stalwart / JMAP.
define('MAIL_ENABLED', false);
define('MAIL_JMAP_URL', 'https://stalwart.dono0530.online');
define('MAIL_ADDRESS', 'clouddrop@dono0530.online');
define('MAIL_PASSWORD_FILE', '/etc/clouddrop/mail-password');
define('MAIL_SITE_URL', 'https://clouddrop.dono0530.online');
// ── SESSION ──────────────────────────────────────────────────────
// Identifiant immuable du compte principal, vérifié conjointement avec son rôle.
define('SUPER_ADMIN_ID', 1);
define('SESSION_NAME', 'CLOUDDROP_SESSION');
define('SESSION_LIFETIME', 30 * 86400); // Durée d’inactivité maximale en secondes

// ── UPLOADS ──────────────────────────────────────────────────────
define('UPLOAD_DIR', '/var/lib/clouddrop/files/'); // Hors du webroot
define('TEMP_DIR', '/var/lib/clouddrop/temp/'); // Hors du webroot, même volume recommandé
define('UPLOAD_LOCK_DIR', '/var/lib/clouddrop/.clouddrop_locks/'); // Verrous hors des morceaux temporaires
define('AVATAR_DIR', UPLOAD_DIR . 'avatars/'); // Photos de profil, servies uniquement via PHP
define('MAX_FILE_SIZE', 100 * 1024 * 1024 * 1024); // 100 Go par fichier
define('USER_STORAGE_QUOTA', 100 * 1024 * 1024 * 1024); // Quota cumulé par compte
define('CHUNK_SIZE', 8 * 1024 * 1024); // 8 Mio par requête
define('UPLOAD_CONCURRENT_LIMIT', 2); // Maximum d'envois simultanés par compte
define('UPLOAD_CHUNK_CONCURRENCY', 3); // Morceaux simultanés par fichier
define('UPLOAD_V2_USERS', []); // Identifiants entiers des comptes pilotes, vide par défaut
define('UPLOAD_RESUME_TTL', 600); // Reprise d'un upload interrompu pendant 10 minutes
define('UPLOAD_MIN_FREE_BYTES', 1024 * 1024 * 1024); // Garder au moins 1 Gio libre sur les volumes temporaires et fichiers
define('UPLOAD_SYNC_FINALIZE_MAX_SIZE', 16 * 1024 * 1024); // Finalisation immédiate dans la requête jusqu'à 16 Mio
define('UPLOAD_FINALIZE_MAX_ATTEMPTS', 8); // Après ces échecs, conserver une erreur visible puis nettoyer à expiration
define('PHP_CLI_BINARY', '/usr/bin/php84'); // Binaire CLI PHP vérifié pour les gros uploads; adapter au serveur
define('UPLOAD_LOG_FILE', TEMP_DIR . 'upload-finalizer.log'); // Journal privé hors webroot
// Chiffrement applicatif : activez-le seulement après avoir exécuté la migration CLI.
// La clé est un fichier base64 de 32 octets, hors webroot et hors dépôt Git.
define('ENCRYPTION_REQUIRED', true);
define('ENCRYPTION_KEY_FILE', '/etc/clouddrop/master.key');
define('ENCRYPTION_BLOCK_SIZE', 65536); // 64 Kio, compatible avec les requêtes Range.
// Si cloudflared tourne sur une autre machine ou dans un conteneur, indiquez
// ici l'adresse source vue par Apache. Une liste explicite exclut les autres
// pairs, y compris les connexions locales. Les journaux gardent l'adresse réelle CF-Connecting-IP (IPv4 ou
// IPv6); une adresse Pseudo IPv4 n'est pas une adresse publique du visiteur.
define('TRUSTED_PROXY_CIDRS', ['192.168.1.96/32']);
define('SHARE_DURATIONS', [1, 24, 168, 720]); // heures
define('SHARE_MAX_DURATION_HOURS', 8760); // échéance personnalisée : jusqu'à un an
define('SHARE_DOWNLOAD_LIMITS', [1, 5, 10, 25, 50, 100]);

// ── SÉCURITÉ ─────────────────────────────────────────────────────
define('CSRF_TOKEN_NAME', '_csrf_token');
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_ACCOUNT_MAX_ATTEMPTS', 10);
// Confirmation de mot de passe pour une action sensible (superadmin, changement de mot de passe).
define('SENSITIVE_PASSWORD_IP_MAX_ATTEMPTS', 5);
define('SENSITIVE_PASSWORD_ACCOUNT_MAX_ATTEMPTS', 10);
define('SESSION_COOKIE_SECURE', null); // null = détection HTTPS directe ou Cloudflare
define('LOGIN_LOCKOUT_TIME', 900);
define('BCRYPT_COST', 12);

define('IMAGE_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp']);


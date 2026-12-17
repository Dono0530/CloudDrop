<?php
/**
 * INITIALISATION - À inclure en premier dans chaque page
 * Configure sessions, sécurité, et autoload
 */

// ── FUSEAU HORAIRE FRANCE ──────────────────────────────────────
date_default_timezone_set('Europe/Paris');

// Charger la config
require_once __DIR__ . '/config.php';
defined('SUPER_ADMIN_ID') || define('SUPER_ADMIN_ID', 1);
defined('APP_DEBUG') || define('APP_DEBUG', false);
if (!APP_DEBUG) {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
}


// E-mails transactionnels via Stalwart / JMAP.
defined('MAIL_ENABLED') || define('MAIL_ENABLED', false);
defined('MAIL_JMAP_URL') || define('MAIL_JMAP_URL', 'https://stalwart.dono0530.online');
defined('MAIL_ADDRESS') || define('MAIL_ADDRESS', 'clouddrop@dono0530.online');
defined('MAIL_PASSWORD_FILE') || define('MAIL_PASSWORD_FILE', '/etc/clouddrop/mail-password');
defined('MAIL_SITE_URL') || define('MAIL_SITE_URL', 'https://clouddrop.dono0530.online');
// Valeurs par défaut compatibles avec les anciens fichiers config.php ignorés par Git.
defined('UPLOAD_CONCURRENT_LIMIT') || define('UPLOAD_CONCURRENT_LIMIT', 2);
defined('UPLOAD_V2_USERS') || define('UPLOAD_V2_USERS', []);
defined('UPLOAD_CHUNK_CONCURRENCY') || define('UPLOAD_CHUNK_CONCURRENCY', 3);
defined('USER_STORAGE_QUOTA') || define('USER_STORAGE_QUOTA', MAX_FILE_SIZE);
defined('AVATAR_DIR') || define('AVATAR_DIR', rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'avatars' . DIRECTORY_SEPARATOR);
// Les fragments d'un upload interrompu restent disponibles 10 minutes afin
// que la même personne puisse reprendre son transfert après une reconnexion.
defined('UPLOAD_RESUME_TTL') || define('UPLOAD_RESUME_TTL', 600);
defined('UPLOAD_MIN_FREE_BYTES') || define('UPLOAD_MIN_FREE_BYTES', 1024 * 1024 * 1024);
defined('UPLOAD_LOCK_DIR') || define('UPLOAD_LOCK_DIR',
    rtrim(dirname(rtrim(UPLOAD_DIR, DIRECTORY_SEPARATOR)), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.clouddrop_locks' . DIRECTORY_SEPARATOR
);
defined('LOGIN_ACCOUNT_MAX_ATTEMPTS') || define('LOGIN_ACCOUNT_MAX_ATTEMPTS', 10);
defined('SENSITIVE_PASSWORD_IP_MAX_ATTEMPTS') || define('SENSITIVE_PASSWORD_IP_MAX_ATTEMPTS', 5);
defined('SENSITIVE_PASSWORD_ACCOUNT_MAX_ATTEMPTS') || define('SENSITIVE_PASSWORD_ACCOUNT_MAX_ATTEMPTS', 10);
defined('SESSION_COOKIE_SECURE') || define('SESSION_COOKIE_SECURE', null);
defined('SHARE_DURATIONS') || define('SHARE_DURATIONS', [1, 24, 168, 720]);
defined('SHARE_MAX_DURATION_HOURS') || define('SHARE_MAX_DURATION_HOURS', 8760);
defined('SHARE_DOWNLOAD_LIMITS') || define('SHARE_DOWNLOAD_LIMITS', [1, 5, 10, 25, 50, 100]);
defined('ENCRYPTION_REQUIRED') || define('ENCRYPTION_REQUIRED', false);
defined('ENCRYPTION_KEY_FILE') || define('ENCRYPTION_KEY_FILE', '');
defined('ENCRYPTION_BLOCK_SIZE') || define('ENCRYPTION_BLOCK_SIZE', 65536);
defined('TRUSTED_PROXY_CIDRS') || define('TRUSTED_PROXY_CIDRS', []);
defined('UPLOAD_SYNC_FINALIZE_MAX_SIZE') || define('UPLOAD_SYNC_FINALIZE_MAX_SIZE', 16 * 1024 * 1024);
defined('UPLOAD_FINALIZE_MAX_ATTEMPTS') || define('UPLOAD_FINALIZE_MAX_ATTEMPTS', 8);
defined('PHP_CLI_BINARY') || define('PHP_CLI_BINARY', (string)(getenv('CLOUDDROP_PHP_CLI') ?: ''));
defined('UPLOAD_LOG_FILE') || define('UPLOAD_LOG_FILE', rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'upload-finalizer.log');

// ── SESSION SÉCURISÉE ────────────────────────────────────────────
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.name', SESSION_NAME);
    ini_set('session.cookie_httponly', 1);
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.use_strict_mode', 1);
    ini_set('session.use_only_cookies', 1);
    ini_set('session.gc_maxlifetime', SESSION_LIFETIME);
    ini_set('session.cookie_lifetime', 0); // Les visiteurs anonymes gardent un cookie de session.

    $secureCookie = SESSION_COOKIE_SECURE;
    if ($secureCookie === null) {
        $secureCookie = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        if (!$secureCookie && isset($_SERVER['HTTP_CF_VISITOR'])) {
            $visitor = json_decode((string)$_SERVER['HTTP_CF_VISITOR'], true);
            $remoteAddress = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            // CF-Visitor n'est accepté que lorsque l'adresse cliente a été fournie par un pair Cloudflare de confiance.
            if (is_array($visitor) && ($visitor['scheme'] ?? '') === 'https'
                && filter_var($remoteAddress, FILTER_VALIDATE_IP)
                && clouddrop_client_ip() !== $remoteAddress) {
                $secureCookie = true;
            }
        }
    }
    ini_set('session.cookie_secure', $secureCookie ? '1' : '0');

    session_start();
}

/** Renouveler la connexion sans remplacer l’identifiant pendant les envois parallèles. */
function clouddrop_renew_session(): void {
    if (PHP_SAPI === 'cli' || empty($_SESSION['user_id'])) return;
    $now = time();
    $_SESSION['last_activity'] = $now;
    $params = session_get_cookie_params();
    unset($params['lifetime']);
    $params['expires'] = $now + SESSION_LIFETIME;
    setcookie(session_name(), session_id(), $params);
}

if (PHP_SAPI !== 'cli' && !empty($_SESSION['user_id'])) {
    $lastActivity = (int)($_SESSION['last_activity'] ?? $_SESSION['login_time'] ?? 0);
    if (time() - $lastActivity >= SESSION_LIFETIME) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
}

/** Vérifie qu'une IP appartient à un CIDR IPv4 ou IPv6. */
function clouddrop_ip_in_cidr(string $address, string $cidr): bool {
    if (!str_contains($cidr, '/')) return hash_equals($address, $cidr);
    [$network, $prefix] = explode('/', $cidr, 2);
    $addressBinary = @inet_pton($address);
    $networkBinary = @inet_pton($network);
    if ($addressBinary === false || $networkBinary === false || strlen($addressBinary) !== strlen($networkBinary)) return false;
    $prefix = filter_var($prefix, FILTER_VALIDATE_INT);
    if ($prefix === false || $prefix < 0 || $prefix > strlen($addressBinary) * 8) return false;
    $bytes = intdiv($prefix, 8);
    $bits = $prefix % 8;
    if (substr($addressBinary, 0, $bytes) !== substr($networkBinary, 0, $bytes)) return false;
    return $bits === 0 || ((ord($addressBinary[$bytes]) & ((0xff << (8 - $bits)) & 0xff)) === (ord($networkBinary[$bytes]) & ((0xff << (8 - $bits)) & 0xff)));
}

// Résout l'adresse du visiteur seulement si le pair réseau est un proxy de confiance.
function clouddrop_client_ip(): string {
    $remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!filter_var($remoteAddress, FILTER_VALIDATE_IP)) return 'unknown';

    $cloudflareRanges = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    $isCloudflareProxy = false;
    foreach (TRUSTED_PROXY_CIDRS === [] ? $cloudflareRanges : [] as $range) {
        if (clouddrop_ip_in_cidr($remoteAddress, (string)$range)) {
            $isCloudflareProxy = true;
            break;
        }
    }

    $isConfiguredProxy = false;
    foreach (TRUSTED_PROXY_CIDRS ?: ['127.0.0.0/8', '::1/128'] as $range) {
        if (clouddrop_ip_in_cidr($remoteAddress, (string)$range)) {
            $isConfiguredProxy = true;
            break;
        }
    }
    if (!$isCloudflareProxy && !$isConfiguredProxy) return $remoteAddress;

    $clientAddress = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if (filter_var($clientAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $clientAddress;
    // Keep the visitor's real public address. A Pseudo IPv4 header is synthetic
    // (Class E) and must not be stored as the client's actual IP.
    if (filter_var($clientAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return $clientAddress;

    // A custom proxy may expose only X-Forwarded-For. Trust that fallback only
    // when its direct peer is explicitly configured (or is local cloudflared).
    if ($isConfiguredProxy) {
        $forwarded = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        $forwarded = array_values(array_filter($forwarded, static fn(string $ip): bool => (bool)filter_var($ip, FILTER_VALIDATE_IP)));
        if ($forwarded !== []) return end($forwarded) ?: $remoteAddress;
    }
    return $remoteAddress;
}

/** Masque les anciennes adresses Pseudo IPv4 Cloudflare, qui ne sont pas réversibles. */
function clouddrop_display_ip(string $address): string {
    $address = trim($address);
    return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && clouddrop_ip_in_cidr($address, '240.0.0.0/4')
        ? 'IPv4 synthétique Cloudflare (ancienne entrée)'
        : $address;
}

// ── HEADERS DE SÉCURITÉ ──────────────────────────────────────────
if (PHP_SAPI !== 'cli') {
    defined('CSP_NONCE') || define('CSP_NONCE', base64_encode(random_bytes(18)));
    $scriptNonce = CSP_NONCE;
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'self'; form-action 'self'; img-src 'self' data: blob:; media-src 'self' blob:; frame-src 'self' blob: https://challenges.cloudflare.com; style-src 'self' 'unsafe-inline'; script-src 'self' 'nonce-{$scriptNonce}' https://challenges.cloudflare.com; font-src 'self' data:; connect-src 'self' https://challenges.cloudflare.com");
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    } elseif (isset($_SERVER['HTTP_CF_VISITOR'])) {
        $visitorForHsts = json_decode((string)$_SERVER['HTTP_CF_VISITOR'], true);
        if (is_array($visitorForHsts) && ($visitorForHsts['scheme'] ?? '') === 'https'
            && clouddrop_client_ip() !== ($_SERVER['REMOTE_ADDR'] ?? '')) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    // ── CSRF TOKEN ───────────────────────────────────────────────────
    if (empty($_SESSION[CSRF_TOKEN_NAME])) {
        $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
    }
}

require_once __DIR__ . '/../includes/ErrorPage.php';

// ── AUTOLOAD DES CLASSES ─────────────────────────────────────────
spl_autoload_register(function ($class) {
    $paths = [
        __DIR__ . '/',
        __DIR__ . '/../includes/',
    ];
    foreach ($paths as $path) {
        $file = $path . $class . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

require_once __DIR__ . '/../includes/SiteControl.php';
if (ENCRYPTION_REQUIRED && PHP_SAPI !== 'cli') {
    try {
        CryptoManager::assertReady();
    } catch (Throwable $e) {
        error_log('CloudDrop encryption unavailable: ' . $e->getMessage());
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        exit('Le stockage sécurisé est indisponible. Contactez l’administrateur du service.');
    }
}
if (PHP_SAPI !== 'cli') SiteControl::enforceRequestPolicy();
if (($_SERVER['SCRIPT_NAME'] ?? '') !== '/auth/logout.php') clouddrop_renew_session();

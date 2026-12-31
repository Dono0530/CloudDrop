<?php
/**
 * CLASSE AUTH - Gestion de l'authentification
 * Login, register, logout, vérification de rôle
 */

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../config/Database.php';

class Auth {

    /**
     * Vérifier si l'utilisateur est connecté
     */
    public static function isLoggedIn(): bool {
        return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
    }

    /**
     * Vérifier si l'utilisateur est admin
     */
    public static function isSuperAdmin(): bool {
        return self::isLoggedIn() && ($_SESSION['user_role'] ?? '') === 'super_admin'
            && (int)$_SESSION['user_id'] === SUPER_ADMIN_ID;
    }

    public static function isAdmin(): bool {
        return self::isLoggedIn() && in_array($_SESSION['user_role'] ?? '', ['admin', 'super_admin'], true);
    }

    /**
     * Exiger une connexion (redirige si non connecté)
     */
    public static function requireLogin(): void {
        if (!self::isLoggedIn()) {
            if (self::isAjax()) {
                JsonResponse::error('Connexion requise', 401);
            }
            header('Location: /connexion');
            exit;
        }
    }

    /**
     * Exiger le rôle admin
     */
    public static function requireAdmin(): void {
        self::requireLogin();
        if (!self::isAdmin()) {
            render_error_page(403);
        }
    }

    /**
     * Connexion avec protection brute-force
     */
    public static function login(string $username, string $password): array {
        $db = Database::getInstance();
        $username = trim($username);
        $normalizedUsername = function_exists('mb_strtolower')
            ? mb_strtolower(substr($username, 0, 100), 'UTF-8')
            : strtolower(substr($username, 0, 100));

        $ip = clouddrop_client_ip();
        $locks = DatabaseAdvisoryLock::acquire(array_values(array_filter([
            'login:ip:' . $ip,
            $normalizedUsername === '' ? null : 'login:account:' . $normalizedUsername,
        ])));
        if ($locks === null) {
            return ['success' => false, 'error' => 'Connexion temporairement occupée. Réessayez.'];
        }

        try {
            $ipAttempts = $db->fetchOne(
                "SELECT COUNT(*) AS attempts FROM login_attempts WHERE ip_address = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL ? SECOND)",
                [$ip, LOGIN_LOCKOUT_TIME]
            );
            $accountAttempts = $normalizedUsername === '' ? null : $db->fetchOne(
                "SELECT COUNT(*) AS attempts FROM login_attempts WHERE username = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL ? SECOND)",
                [$normalizedUsername, LOGIN_LOCKOUT_TIME]
            );
            $ipAttemptCount = (int)($ipAttempts['attempts'] ?? 0);
            $accountAttemptCount = (int)($accountAttempts['attempts'] ?? 0);
            if ($ipAttemptCount >= LOGIN_MAX_ATTEMPTS) {
                return ['success' => false, 'error' => 'Identifiants incorrects ou trop de tentatives. Réessayez plus tard.'];
            }

            // Throttle repeated guesses for one account without locking its
            // owner out: a correct password can still log in and clear the
            // account's failed attempts.
            if ($accountAttemptCount >= LOGIN_ACCOUNT_MAX_ATTEMPTS) {
                $delayMicros = min(2000000, 250000 * (1 + $accountAttemptCount - LOGIN_ACCOUNT_MAX_ATTEMPTS));
                usleep($delayMicros);
            }

            $user = $db->fetchOne("SELECT id, pseudo, mdp, role, session_version, password_auth_enabled FROM users WHERE pseudo = ?", [$username]);
            if (!$user || (int)($user['password_auth_enabled'] ?? 1) !== 1 || !password_verify($password, $user['mdp'])) {
                $db->execute(
                    "INSERT INTO login_attempts (ip_address, username, attempted_at) VALUES (?, ?, NOW())",
                    [$ip, $normalizedUsername]
                );
                return ['success' => false, 'error' => 'Identifiants incorrects'];
            }

            $ban = SiteControl::isUserBanned((int)$user['id']);
            if ($ban) {
                return ['success' => false, 'error' => SiteControl::formatBanMessage($ban, true)];
            }

            if (password_needs_rehash($user['mdp'], PASSWORD_DEFAULT, ['cost' => BCRYPT_COST])) {
                $newHash = password_hash($password, PASSWORD_DEFAULT, ['cost' => BCRYPT_COST]);
                $db->execute("UPDATE users SET mdp = ? WHERE id = ? AND mdp = ?", [$newHash, $user['id'], $user['mdp']]);
            }

            // Clear failures from every source IP after valid authentication.
            $db->execute("DELETE FROM login_attempts WHERE username = ?", [$normalizedUsername]);

            self::establishSession($user);

            return ['success' => true, 'user' => ['id' => $user['id'], 'pseudo' => $user['pseudo'], 'role' => $user['role']]];
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
    }

    /** Establish a fresh authenticated session after a trusted identity provider response. */
    public static function establishSession(array $user): void {
        if ((int)($user['id'] ?? 0) <= 0 || !is_string($user['pseudo'] ?? null)
            || !in_array($user['role'] ?? null, ['user', 'admin', 'super_admin'], true)) {
            throw new InvalidArgumentException('Compte CloudDrop invalide.');
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['username'] = $user['pseudo'];
        $_SESSION['user_role'] = $user['role'];
        $_SESSION['logged_in'] = true;
        $_SESSION['session_version'] = (int)$user['session_version'];
        $_SESSION['login_time'] = time();
        clouddrop_renew_session();
        $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
        try {
            Database::getInstance()->execute(
                "INSERT INTO activity_log (user_id, action, ip_address, created_at) VALUES (?, 'login', ?, NOW())",
                [(int)$user['id'], clouddrop_client_ip()]
            );
        } catch (Throwable $exception) {
            error_log('CloudDrop login activity logging failed: ' . $exception->getMessage());
        }
    }

    /** Rotate a session after a security-sensitive account change. */
    public static function refreshSession(): void {
        if (!self::isLoggedIn()) throw new RuntimeException('Connexion requise.');
        session_regenerate_id(true);
        clouddrop_renew_session();
        $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
    }

    /**
     * Inscription
     */
    public static function register(string $username, string $password, string $confirmPassword, ?string $email = null): array {
        $db = Database::getInstance();

        // Validations
        $username = trim($username);
        if (empty($username) || empty($password)) {
            return ['success' => false, 'error' => 'Tous les champs sont requis'];
        }
        if (strlen($username) < 3 || strlen($username) > 30) {
            return ['success' => false, 'error' => 'Le nom d\'utilisateur doit faire entre 3 et 30 caractères'];
        }
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $username)) {
            return ['success' => false, 'field' => 'username', 'error' => 'Le nom d’utilisateur ne peut contenir que des lettres de A à Z sans accent, des chiffres, des tirets (-) et des tirets bas (_).'];
        }
        $passwordLength = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
        if ($passwordLength < 12) {
            return ['success' => false, 'error' => 'Le mot de passe doit faire au moins 12 caractères'];
        }
        // PASSWORD_DEFAULT utilise bcrypt sur les versions PHP actuelles ; éviter sa limite silencieuse de 72 octets.
        if (strlen($password) > 72) {
            return ['success' => false, 'error' => 'Le mot de passe ne peut pas dépasser 72 octets'];
        }
        if ($password !== $confirmPassword) {
            return ['success' => false, 'error' => 'Les mots de passe ne correspondent pas'];
        }

        // Le nom superadmin est réservé, même si le compte n'a pas encore été créé.
        if (strcasecmp($username, 'Dono0530') === 0) {
            return ['success' => false, 'error' => 'Ce nom d’utilisateur est réservé'];
        }

        $email = AccountMail::normalize($email);
        if (Mailer::enabled() && $email === null) {
            return ['success' => false, 'error' => 'Une adresse e-mail valide est requise.'];
        }

        $email = Mailer::enabled() ? $email : null;
        $locks = DatabaseAdvisoryLock::acquire(['register:' . strtolower($username), $email === null ? '' : AccountMail::lockKey($email)]);
        if ($locks === null) return ['success' => false, 'error' => 'Inscription temporairement occupée. Réessayez.'];
        try {
            if ($email !== null && AccountMail::isTaken($email)) {
                return ['success' => false, 'error' => 'Cette adresse e-mail est déjà utilisée. Connectez-vous ou utilisez « Mot de passe oublié ? ».'];
            }
            if ($db->fetchOne('SELECT id FROM users WHERE pseudo = ?', [$username])) {
                return ['success' => false, 'error' => 'Ce nom d’utilisateur est déjà utilisé.'];
            }
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT, ['cost' => BCRYPT_COST]);
            if ($email === null) {
                $userId = $db->insert("INSERT INTO users (pseudo, mdp, role, created_at) VALUES (?, ?, 'user', NOW())", [$username, $hashedPassword]);
            } else {
                // Réserver l’adresse dès l’inscription. Seule la validation active la récupération.
                $userId = $db->insert(
                    "INSERT INTO users (pseudo, mdp, email, role, created_at) VALUES (?, ?, ?, 'user', NOW())",
                    [$username, $hashedPassword, $email]
                );
            }
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            return ['success' => false, 'error' => 'Ce pseudo ou cette adresse e-mail est déjà utilisé.'];
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }

        if (Mailer::enabled() && $email !== null) {
            try {
                AccountMail::requestVerification((int)$userId, $email);
            } catch (Throwable $e) {
                error_log('CloudDrop: envoi du message d’inscription indisponible.');
            }
        }
        return ['success' => true, 'message' => 'Votre compte a été créé.'];
    }

    /**
     * Déconnexion
     */
    public static function logout(): void {
        if (self::isLoggedIn()) {
            $db = Database::getInstance();
            $db->execute("INSERT INTO activity_log (user_id, action, ip_address, created_at) VALUES (?, 'logout', ?, NOW())",
                [$_SESSION['user_id'], clouddrop_client_ip()]);
        }

        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p["path"], $p["domain"], $p["secure"], $p["httponly"]);
        }
        session_destroy();
    }

    /** Clear the authenticated identity but keep a fresh anonymous session for the deletion result notice. */
    public static function logoutAfterAccountDeletion(): void {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
    }

    /**
     * Obtenir les infos de l'utilisateur connecté
     */
    public static function getUser(): ?array {
        if (!self::isLoggedIn()) return null;
        $db = Database::getInstance();
        return $db->fetchOne("SELECT id, pseudo, role, password_auth_enabled, avatar_filename, ui_style, created_at FROM users WHERE id = ?", [$_SESSION['user_id']]);
    }

    /** Demande le mot de passe courant avant une action sensible. */
    public static function verifyCurrentPassword(string $password): bool {
        if (!self::isLoggedIn() || $password === '') return false;
        return self::verifyAccountPassword((int)$_SESSION['user_id'], $password);
    }

    // The calling endpoint must obtain the user ID from a verified session or device.
    public static function verifyAccountPassword(int $userId, string $password): bool {
        if ($userId <= 0 || $password === '') return false;
        $db = Database::getInstance();
        // Le préfixe ne peut pas entrer en collision avec un pseudo valide et
        // permet de réutiliser la table de rate limiting existante sans exposer
        // un mot de passe ni modifier le schéma de production.
        $attemptKey = 'reauth:' . $userId;
        $ip = clouddrop_client_ip();
        $locks = DatabaseAdvisoryLock::acquire([
            'reauth:ip:' . $ip,
            'reauth:account:' . $userId,
        ]);
        if ($locks === null) {
            $_SESSION['sensitive_password_rate_limited_until'] = time() + 2;
            return false;
        }

        try {
            $ipAttempts = $db->fetchOne(
                'SELECT COUNT(*) AS attempts FROM login_attempts WHERE ip_address = ? AND username = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL ? SECOND)',
                [$ip, $attemptKey, LOGIN_LOCKOUT_TIME]
            );
            $accountAttempts = $db->fetchOne(
                'SELECT COUNT(*) AS attempts FROM login_attempts WHERE username = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL ? SECOND)',
                [$attemptKey, LOGIN_LOCKOUT_TIME]
            );
            if ((int)($ipAttempts['attempts'] ?? 0) >= SENSITIVE_PASSWORD_IP_MAX_ATTEMPTS
                || (int)($accountAttempts['attempts'] ?? 0) >= SENSITIVE_PASSWORD_ACCOUNT_MAX_ATTEMPTS) {
                $_SESSION['sensitive_password_rate_limited_until'] = time() + LOGIN_LOCKOUT_TIME;
                return false;
            }

            $user = $db->fetchOne('SELECT mdp, password_auth_enabled FROM users WHERE id = ?', [$userId]);
            if ($user === null || (int)($user['password_auth_enabled'] ?? 1) !== 1) return false;
            if (!password_verify($password, (string)$user['mdp'])) {
                $db->execute(
                    'INSERT INTO login_attempts (ip_address, username, attempted_at) VALUES (?, ?, NOW())',
                    [$ip, $attemptKey]
                );
                return false;
            }

            $db->execute('DELETE FROM login_attempts WHERE username = ?', [$attemptKey]);
            unset($_SESSION['sensitive_password_rate_limited_until']);
            return true;
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
    }

    public static function isSensitivePasswordRateLimited(): bool {
        return (int)($_SESSION['sensitive_password_rate_limited_until'] ?? 0) > time();
    }

    /**
     * Vérifier si la requête est AJAX
     */
    private static function isAjax(): bool {
        return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    }

    /**
     * Valider le token CSRF
     */
    public static function validateCsrf(mixed $token): bool {
        return is_string($token) && isset($_SESSION[CSRF_TOKEN_NAME]) && hash_equals($_SESSION[CSRF_TOKEN_NAME], $token);
    }

    /**
     * Obtenir le token CSRF pour les formulaires
     */
    public static function csrfField(): string {
        return '<input type="hidden" name="' . CSRF_TOKEN_NAME . '" value="' . $_SESSION[CSRF_TOKEN_NAME] . '">';
    }

    public static function verifyTurnstile(mixed $token): bool {
        if (!is_string($token) || $token === '' || strlen($token) > 2048) return false;
        $data = http_build_query([
            'secret' => TURNSTILE_SECRET_KEY,
            'response' => $token,
        ]);
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($data) . "\r\n",
                'content' => $data,
                'timeout' => 10,
            ],
        ]);
        $response = @file_get_contents('https://challenges.cloudflare.com/turnstile/v0/siteverify', false, $context);
        if ($response === false) return false;
        $body = json_decode($response, true);
        return !empty($body['success']);
    }
}

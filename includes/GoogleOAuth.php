<?php
declare(strict_types=1);

/** Sign-in with Google through the OpenID Connect authorization-code flow. */
final class GoogleOAuth
{
    private const PROVIDER = 'google';
    private const AUTHORIZATION_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const USERINFO_ENDPOINT = 'https://openidconnect.googleapis.com/v1/userinfo';
    private const DISCOVERY_ENDPOINT = 'https://accounts.google.com/.well-known/openid-configuration';
    private const JWKS_CACHE_FILE = '.clouddrop-google-oidc-jwks.json';
    private static ?array $memoryJwks = null;
    private static int $memoryJwksExpiresAt = 0;

    public static function isConfigured(): bool
    {
        return self::clientId() !== ''
            && self::clientSecret() !== ''
            && self::isValidRedirectUri(self::redirectUri())
            && function_exists('curl_init')
            && function_exists('openssl_verify');
    }

    public static function authorizationUrl(string $mode = 'login', int $userId = 0, ?string $passwordHash = null): string
    {
        if (!self::isConfigured()) throw new RuntimeException('La connexion Google n’est pas configurée.');
        $accountModes = ['link', 'delete', 'password'];
        if (!in_array($mode, ['login', ...$accountModes], true)
            || (in_array($mode, $accountModes, true) && $userId <= 0)
            || ($mode === 'password' && (!is_string($passwordHash) || strlen($passwordHash) < 20 || strlen($passwordHash) > 255))
            || ($mode !== 'password' && $passwordHash !== null)) {
            throw new InvalidArgumentException('Flux Google invalide.');
        }

        $state = self::base64UrlEncode(random_bytes(32));
        $nonce = self::base64UrlEncode(random_bytes(32));
        $verifier = self::base64UrlEncode(random_bytes(32));
        $now = time();
        $pendingFlows = self::pendingFlows();
        foreach ($pendingFlows as $pendingState => $pendingFlow) {
            if (!is_array($pendingFlow) || $now - (int)($pendingFlow['created_at'] ?? 0) > 600) {
                unset($pendingFlows[$pendingState]);
            }
        }
        $pendingFlows[$state] = [
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'mode' => $mode,
            'user_id' => in_array($mode, $accountModes, true) ? $userId : 0,
            'password_hash' => $mode === 'password' ? $passwordHash : null,
            'created_at' => $now,
        ];
        if (count($pendingFlows) > 5) $pendingFlows = array_slice($pendingFlows, -5, null, true);
        $_SESSION['google_oauth_pending'] = $pendingFlows;

        $parameters = [
            'client_id' => self::clientId(),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64UrlEncode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ];

        return self::AUTHORIZATION_ENDPOINT . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    /** Build an interstitial so CSP form-action does not block a POST redirect to Google in Chromium. */
    public static function authorizationRedirectPage(string $authorizationUrl): string
    {
        $parts = parse_url($authorizationUrl);
        if (!is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string)($parts['host'] ?? '')) !== 'accounts.google.com'
            || ($parts['path'] ?? '') !== '/o/oauth2/v2/auth'
            || array_intersect(['user', 'pass', 'port', 'fragment'], array_keys($parts)) !== []
            || preg_match('/[\x00-\x20\x7f]/', $authorizationUrl) === 1) {
            throw new InvalidArgumentException('URL de redirection Google invalide.');
        }

        $escapedUrl = htmlspecialchars($authorizationUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="referrer" content="no-referrer">'
            . '<meta http-equiv="refresh" content="0;url=' . $escapedUrl . '">'
            . '<title>Redirection vers Google</title></head><body><main>'
            . '<p>Redirection vers Google…</p>'
            . '<p><a href="' . $escapedUrl . '">Cliquez ici si la redirection ne démarre pas.</a></p>'
            . '</main></body></html>';
    }

    /** Complete a POST-started OAuth flow through a same-origin page, then navigate to Google. */
    public static function redirectToAuthorization(string $authorizationUrl): never
    {
        header('Cache-Control: no-store, max-age=0');
        header('Content-Type: text/html; charset=UTF-8');
        header('Referrer-Policy: no-referrer');
        echo self::authorizationRedirectPage($authorizationUrl);
        exit;
    }

    /** @return array{mode:string,user_id:int,nonce:string,verifier:string,code:string,password_hash:?string} */
    public static function consumeCallback(): array
    {
        $state = $_GET['state'] ?? null;
        $pendingFlows = self::pendingFlows();
        $pending = is_string($state) ? ($pendingFlows[$state] ?? null) : null;
        if (is_string($state)) unset($pendingFlows[$state]);
        if ($pendingFlows === []) unset($_SESSION['google_oauth_pending']);
        else $_SESSION['google_oauth_pending'] = $pendingFlows;

        if (!is_array($pending) || !is_string($pending['state'] ?? null)
            || !is_string($state) || !hash_equals($pending['state'], $state)
            || time() - (int)($pending['created_at'] ?? 0) > 600
            || !in_array($pending['mode'] ?? null, ['login', 'link', 'delete', 'password'], true)) {
            throw new RuntimeException('La vérification de la réponse Google a échoué.');
        }

        if (isset($_GET['error']) || !is_string($_GET['code'] ?? null) || $_GET['code'] === '' || strlen($_GET['code']) > 2048) {
            throw new RuntimeException('La connexion Google a été annulée ou refusée.');
        }

        return [
            'mode' => (string)$pending['mode'],
            'user_id' => (int)($pending['user_id'] ?? 0),
            'nonce' => (string)($pending['nonce'] ?? ''),
            'verifier' => (string)($pending['verifier'] ?? ''),
            'code' => $_GET['code'],
            'password_hash' => is_string($pending['password_hash'] ?? null) ? $pending['password_hash'] : null,
        ];
    }

    /** Return the mode bound to this session's callback state without consuming it. */
    public static function pendingCallbackMode(): ?string
    {
        $state = $_GET['state'] ?? null;
        if (!is_string($state)) return null;
        $pending = self::pendingFlows()[$state] ?? null;
        if (!is_array($pending) || !is_string($pending['state'] ?? null)
            || !hash_equals($pending['state'], $state)) return null;
        $mode = $pending['mode'] ?? null;
        return is_string($mode) && in_array($mode, ['login', 'link', 'delete', 'password'], true) ? $mode : null;
    }

    /** @return array<string,array<string,mixed>> */
    private static function pendingFlows(): array
    {
        $pending = $_SESSION['google_oauth_pending'] ?? null;
        if (!is_array($pending)) return [];
        // Accept sessions created by the previous single-flow format during deployment.
        $flows = is_string($pending['state'] ?? null) ? [$pending['state'] => $pending] : $pending;
        $now = time();
        foreach ($flows as $state => $flow) {
            if (!is_string($state) || !is_array($flow)
                || $now - (int)($flow['created_at'] ?? 0) > 600
                || (int)($flow['created_at'] ?? 0) > $now + 60) {
                unset($flows[$state]);
            }
        }
        if ($flows === []) unset($_SESSION['google_oauth_pending']);
        else $_SESSION['google_oauth_pending'] = $flows;
        return $flows;
    }

    /** @param array{nonce:string,verifier:string,code:string} $context @return array<string,mixed> */
    public static function exchangeAndVerify(array $context): array
    {
        if (!self::isConfigured()) throw new RuntimeException('La connexion Google n’est pas configurée.');
        $response = self::requestJson(self::TOKEN_ENDPOINT, [
            'code' => $context['code'],
            'client_id' => self::clientId(),
            'client_secret' => self::clientSecret(),
            'redirect_uri' => self::redirectUri(),
            'grant_type' => 'authorization_code',
            'code_verifier' => $context['verifier'],
        ]);
        $idToken = $response['json']['id_token'] ?? null;
        if (!is_string($idToken) || $idToken === '') throw new RuntimeException('Google n’a pas renvoyé de jeton d’identité.');

        $jwks = self::getJwks();
        try {
            $claims = self::verifyIdTokenWithJwks($idToken, $jwks, $context['nonce'], self::clientId());
        } catch (Throwable $firstFailure) {
            // Google may rotate signing keys before the advertised cache expires.
            $freshJwks = self::getJwks(true);
            if ($freshJwks === $jwks) throw $firstFailure;
            $claims = self::verifyIdTokenWithJwks($idToken, $freshJwks, $context['nonce'], self::clientId());
        }

        $accessToken = $response['json']['access_token'] ?? null;
        if ((!is_string($claims['name'] ?? null) || !is_string($claims['picture'] ?? null))
            && is_string($accessToken) && strlen($accessToken) <= 8192
            && preg_match('/\A[A-Za-z0-9._~+\/-]+=*\z/D', $accessToken) === 1) {
            $claims = array_replace($claims, self::fetchUserInfoProfile($accessToken, (string)$claims['sub']));
        }
        return $claims;
    }

    /** @param array<string,mixed> $jwks @return array<string,mixed> */
    public static function verifyIdTokenWithJwks(
        string $token,
        array $jwks,
        string $expectedNonce,
        string $expectedAudience,
        ?int $now = null
    ): array {
        if ($token === '' || strlen($token) > 16384) throw new RuntimeException('Jeton Google invalide.');
        $parts = explode('.', $token);
        if (count($parts) !== 3) throw new RuntimeException('Jeton Google invalide.');
        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $header = json_decode(self::base64UrlDecode($encodedHeader), true, 16, JSON_THROW_ON_ERROR);
        $claims = json_decode(self::base64UrlDecode($encodedPayload), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? null) !== 'RS256'
            || (isset($header['typ']) && $header['typ'] !== 'JWT') || !is_string($header['kid'] ?? null)) {
            throw new RuntimeException('En-tête de jeton Google invalide.');
        }

        $key = null;
        foreach (($jwks['keys'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['kid'] ?? null) === $header['kid']) {
                $key = $candidate;
                break;
            }
        }
        if (!is_array($key) || ($key['kty'] ?? null) !== 'RSA'
            || (isset($key['use']) && $key['use'] !== 'sig')
            || (isset($key['alg']) && $key['alg'] !== 'RS256')) {
            throw new RuntimeException('Clé de signature Google introuvable.');
        }

        $publicKey = self::rsaPublicKeyFromJwk($key);
        $signature = self::base64UrlDecode($encodedSignature);
        $verified = openssl_verify($encodedHeader . '.' . $encodedPayload, $signature, $publicKey, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) throw new RuntimeException('La signature du jeton Google est invalide.');

        $now ??= time();
        $issuer = $claims['iss'] ?? null;
        $audience = $claims['aud'] ?? null;
        $audienceMatches = is_string($audience) && hash_equals($expectedAudience, $audience);
        if (is_array($audience)) {
            $audienceMatches = in_array($expectedAudience, $audience, true)
                && (count($audience) === 1 || ($claims['azp'] ?? null) === $expectedAudience);
        }
        if (!in_array($issuer, ['https://accounts.google.com', 'accounts.google.com'], true)
            || !$audienceMatches
            || (isset($claims['azp']) && $claims['azp'] !== $expectedAudience)
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= $now
            || !is_int($claims['iat'] ?? null) || $claims['iat'] > $now + 60
            || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now + 60))
            || !is_string($claims['nonce'] ?? null) || !hash_equals($expectedNonce, $claims['nonce'])) {
            throw new RuntimeException('Les informations du jeton Google ne sont pas valides.');
        }

        $subject = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;
        $emailVerified = ($claims['email_verified'] ?? false) === true
            || ($claims['email_verified'] ?? null) === 'true';
        if (!is_string($subject) || $subject === '' || strlen($subject) > 191
            || !is_string($email) || strlen($email) > 254
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false || !$emailVerified) {
            throw new RuntimeException('Google n’a pas confirmé une adresse courriel valide.');
        }

        $claims['email'] = $email;
        return $claims;
    }

    /** @param array<string,mixed> $claims @return array{id:int,pseudo:string,role:string,session_version:int,password_auth_enabled:int} */
    public static function findOrCreateUser(array $claims): array
    {
        $subject = self::validatedSubject($claims);
        $email = self::validatedEmail($claims);
        $db = Database::getInstance();
        $pseudoBase = self::pseudoBase($claims);
        $locks = DatabaseAdvisoryLock::acquire([
            'google:subject:' . $subject,
            AccountMail::lockKey($email),
            'google:pseudo:' . strtolower($pseudoBase),
        ]);
        if ($locks === null) throw new RuntimeException('Connexion Google temporairement occupée.');

        $pdo = $db->getPdo();
        try {
            $pdo->beginTransaction();
            $linked = $db->fetchOne(
                'SELECT user_id FROM oauth_accounts WHERE provider = ? AND provider_subject = ? LIMIT 1',
                [self::PROVIDER, $subject]
            );
            if ($linked !== null) {
                $user = self::userById($db, (int)$linked['user_id']);
                if ($user === null) throw new RuntimeException('Le compte CloudDrop lié n’existe plus.');
                if (AccountMail::isTaken($email, (int)$user['id'], false)) {
                    $pdo->commit();
                    return self::syncGoogleProfile($user, $claims);
                }
                $db->execute(
                    'UPDATE oauth_accounts SET email = ?, email_verified = 1 WHERE provider = ? AND provider_subject = ?',
                    [$email, self::PROVIDER, $subject]
                );
                AccountMail::syncVerifiedGoogleEmail((int)$user['id']);
                $pdo->commit();
                return self::syncGoogleProfile($user, $claims);
            }

            if (AccountMail::isTaken($email)) {
                throw new DomainException('Cette adresse est déjà utilisée. Connectez-vous à votre compte CloudDrop pour y associer Google depuis votre profil.');
            }

            $pseudo = self::uniquePseudo($db, $pseudoBase);
            $randomPasswordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT, ['cost' => BCRYPT_COST]);
            if (!is_string($randomPasswordHash)) throw new RuntimeException('Impossible de préparer le compte Google.');
            $userId = (int)$db->insert(
                "INSERT INTO users (pseudo, mdp, password_auth_enabled, role, created_at) VALUES (?, ?, 0, 'user', NOW())",
                [$pseudo, $randomPasswordHash]
            );
            $db->execute(
                'INSERT INTO oauth_accounts (user_id, provider, provider_subject, email, email_verified, created_at) VALUES (?, ?, ?, ?, 1, NOW())',
                [$userId, self::PROVIDER, $subject, $email]
            );
            AccountMail::syncVerifiedGoogleEmail($userId);
            $user = self::userById($db, $userId);
            if ($user === null) throw new RuntimeException('La création du compte Google a échoué.');
            $pdo->commit();
            return self::syncGoogleProfile($user, $claims);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
    }

    /** @param array<string,mixed> $claims */
    public static function linkAccount(int $userId, array $claims): void
    {
        if ($userId <= 0) throw new InvalidArgumentException('Compte CloudDrop invalide.');
        $subject = self::validatedSubject($claims);
        $email = self::validatedEmail($claims);
        $db = Database::getInstance();
        $locks = DatabaseAdvisoryLock::acquire([
            'google:subject:' . $subject,
            AccountMail::lockKey($email),
            'google:user:' . $userId,
            'google:pseudo:' . strtolower(self::pseudoBase($claims)),
        ]);
        if ($locks === null) throw new RuntimeException('Liaison Google temporairement occupée.');

        $pdo = $db->getPdo();
        try {
            $pdo->beginTransaction();
            $sameIdentity = $db->fetchOne(
                'SELECT user_id FROM oauth_accounts WHERE provider = ? AND provider_subject = ? LIMIT 1',
                [self::PROVIDER, $subject]
            );
            if ($sameIdentity !== null && (int)$sameIdentity['user_id'] !== $userId) {
                throw new RuntimeException('Ce compte Google est déjà lié à un autre compte CloudDrop.');
            }

            $sameUser = $db->fetchOne(
                'SELECT provider_subject FROM oauth_accounts WHERE provider = ? AND user_id = ? LIMIT 1',
                [self::PROVIDER, $userId]
            );
            if ($sameUser !== null && (string)$sameUser['provider_subject'] !== $subject) {
                throw new RuntimeException('Un autre compte Google est déjà lié à ce compte CloudDrop.');
            }

            if (AccountMail::isTaken($email, $userId)) {
                throw new DomainException('Cette adresse Google est déjà utilisée par un autre compte.');
            }
            if ($sameIdentity === null) {
                $db->execute(
                    'INSERT INTO oauth_accounts (user_id, provider, provider_subject, email, email_verified, created_at) VALUES (?, ?, ?, ?, 1, NOW())',
                    [$userId, self::PROVIDER, $subject, $email]
                );
            } else {
                $db->execute(
                    'UPDATE oauth_accounts SET email = ?, email_verified = 1 WHERE provider = ? AND provider_subject = ?',
                    [$email, self::PROVIDER, $subject]
                );
            }
            AccountMail::syncVerifiedGoogleEmail($userId);
            $db->execute('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$userId]);
            $db->execute(
                "INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, 'account_linked', 'Google', ?, NOW())",
                [$userId, clouddrop_client_ip()]
            );
            $pdo->commit();
            $user = self::userById($db, $userId);
            if ($user !== null) self::syncGoogleProfile($user, $claims);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
    }

    /** Enable local-password sign-in after the linked Google identity is reauthenticated. */
    public static function enablePasswordAuth(int $userId, array $claims, string $passwordHash): void
    {
        if ($userId <= 0 || strlen($passwordHash) < 20 || strlen($passwordHash) > 255) {
            throw new InvalidArgumentException('Données de mot de passe invalides.');
        }
        $subject = self::validatedSubject($claims);
        $db = Database::getInstance();
        $locks = DatabaseAdvisoryLock::acquire(['google:user:' . $userId], 5);
        if ($locks === null) throw new RuntimeException('Modification du compte temporairement occupée.');

        $pdo = $db->getPdo();
        try {
            $pdo->beginTransaction();
            $user = $db->fetchOne('SELECT password_auth_enabled FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($user === null) throw new RuntimeException('Ce compte CloudDrop n’existe plus.');
            if ((int)$user['password_auth_enabled'] !== 0) {
                throw new RuntimeException('Un mot de passe CloudDrop est déjà actif.');
            }
            $linked = $db->fetchOne(
                'SELECT user_id FROM oauth_accounts WHERE provider = ? AND provider_subject = ? FOR UPDATE',
                [self::PROVIDER, $subject]
            );
            if ($linked === null || (int)$linked['user_id'] !== $userId) {
                throw new RuntimeException('Le compte Google confirmé ne correspond pas au compte lié.');
            }
            if ($db->execute(
                'UPDATE users SET mdp = ?, session_version = session_version + 1, password_auth_enabled = 1 WHERE id = ? AND password_auth_enabled = 0',
                [$passwordHash, $userId]
            ) !== 1) {
                throw new RuntimeException('La création du mot de passe n’a pas abouti.');
            }
            $db->execute(
                "INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, 'password', 'Mot de passe CloudDrop créé', ?, NOW())",
                [$userId, clouddrop_client_ip()]
            );
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
    }

    /** Unlink Google only when local-password sign-in remains available. */
    public static function unlinkAccount(int $userId): void
    {
        if ($userId <= 0) throw new InvalidArgumentException('Compte CloudDrop invalide.');
        $db = Database::getInstance();
        $locks = DatabaseAdvisoryLock::acquire(['google:user:' . $userId], 5);
        if ($locks === null) throw new RuntimeException('Modification du compte temporairement occupée.');

        $pdo = $db->getPdo();
        try {
            $pdo->beginTransaction();
            $user = $db->fetchOne('SELECT password_auth_enabled FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($user === null) throw new RuntimeException('Ce compte CloudDrop n’existe plus.');
            if ((int)$user['password_auth_enabled'] !== 1) {
                throw new RuntimeException('Créez d’abord un mot de passe CloudDrop avant de dissocier Google.');
            }
            $linked = $db->fetchOne(
                'SELECT id FROM oauth_accounts WHERE provider = ? AND user_id = ? FOR UPDATE',
                [self::PROVIDER, $userId]
            );
            if ($linked === null) throw new RuntimeException('Aucun compte Google n’est lié.');
            if (Mailer::enabled() && !AccountMail::syncVerifiedGoogleEmail($userId)) {
                throw new DomainException('Confirmez une adresse de sécurité avant de dissocier Google.');
            }
            if ($db->execute('DELETE FROM oauth_accounts WHERE provider = ? AND user_id = ?', [self::PROVIDER, $userId]) !== 1) {
                throw new RuntimeException('La dissociation du compte Google n’a pas abouti.');
            }
            $db->execute('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$userId]);
            $db->execute(
                "INSERT INTO activity_log (user_id, action, details, ip_address, created_at) VALUES (?, 'account_unlinked', 'Google', ?, NOW())",
                [$userId, clouddrop_client_ip()]
            );
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
    }

    /** @return array{email:string,email_verified:bool,created_at:string}|null */
    public static function linkedAccount(int $userId): ?array
    {
        if ($userId <= 0) return null;
        $account = Database::getInstance()->fetchOne(
            'SELECT email, email_verified, created_at FROM oauth_accounts WHERE provider = ? AND user_id = ? LIMIT 1',
            [self::PROVIDER, $userId]
        );
        if ($account === null) return null;
        return ['email' => (string)$account['email'], 'email_verified' => (bool)$account['email_verified'], 'created_at' => (string)$account['created_at']];
    }

    /** Confirm a fresh Google identity belongs to this account before a destructive reauthentication. */
    public static function identityBelongsToUser(int $userId, array $claims): bool
    {
        if ($userId <= 0) return false;
        $subject = self::validatedSubject($claims);
        $account = Database::getInstance()->fetchOne(
            'SELECT user_id FROM oauth_accounts WHERE provider = ? AND provider_subject = ? LIMIT 1',
            [self::PROVIDER, $subject]
        );
        return $account !== null && (int)$account['user_id'] === $userId;
    }

    private static function userById(Database $db, int $userId): ?array
    {
        return $db->fetchOne(
            'SELECT id, pseudo, role, session_version, password_auth_enabled FROM users WHERE id = ? LIMIT 1',
            [$userId]
        );
    }

    private static function clientId(): string
    {
        return self::setting('GOOGLE_OAUTH_CLIENT_ID');
    }

    private static function clientSecret(): string
    {
        return self::setting('GOOGLE_OAUTH_CLIENT_SECRET');
    }

    private static function redirectUri(): string
    {
        $configured = self::setting('GOOGLE_OAUTH_REDIRECT_URI');
        return $configured !== '' ? $configured : 'https://clouddrop.dono0530.online/auth/google_callback.php';
    }

    private static function setting(string $name): string
    {
        $value = defined($name) ? trim((string)constant($name)) : '';
        if ($value !== '') return $value;
        $environmentValue = getenv($name);
        return is_string($environmentValue) ? trim($environmentValue) : '';
    }

    private static function isValidRedirectUri(string $uri): bool
    {
        $parts = parse_url($uri);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['path'])
            || $parts['path'] !== '/auth/google_callback.php'
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []) {
            return false;
        }
        if (strtolower($parts['scheme']) === 'https') return true;
        return strtolower($parts['scheme']) === 'http'
            && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private static function validatedSubject(array $claims): string
    {
        $subject = $claims['sub'] ?? null;
        if (!is_string($subject) || $subject === '' || strlen($subject) > 191) {
            throw new InvalidArgumentException('Identité Google invalide.');
        }
        return $subject;
    }

    private static function validatedEmail(array $claims): string
    {
        $email = $claims['email'] ?? null;
        $verified = ($claims['email_verified'] ?? false) === true || ($claims['email_verified'] ?? null) === 'true';
        if (!is_string($email) || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || !$verified) {
            throw new InvalidArgumentException('Adresse Google non vérifiée.');
        }
        return $email;
    }

    /** Fetch optional Google profile claims transiently and bind them to the verified subject. */
    private static function fetchUserInfoProfile(string $accessToken, string $expectedSubject): array
    {
        try {
            $response = self::requestJson(self::USERINFO_ENDPOINT, null, ['Authorization: Bearer ' . $accessToken]);
            $profile = $response['json'];
            if (!is_string($profile['sub'] ?? null) || !hash_equals($expectedSubject, $profile['sub'])) return [];

            $optionalClaims = [];
            foreach (['name' => 256, 'given_name' => 128, 'picture' => 2048] as $claim => $maxLength) {
                if (is_string($profile[$claim] ?? null) && strlen($profile[$claim]) <= $maxLength) {
                    $optionalClaims[$claim] = $profile[$claim];
                }
            }
            return $optionalClaims;
        } catch (Throwable) {
            error_log('CloudDrop Google profile enrichment failed.');
            return [];
        }
    }

    private static function pseudoBase(array $claims): string
    {
        $candidate = is_string($claims['name'] ?? null) ? trim($claims['name']) : '';
        if ($candidate === '' && is_string($claims['given_name'] ?? null)) $candidate = trim($claims['given_name']);
        if ($candidate === '') $candidate = strstr((string)($claims['email'] ?? ''), '@', true) ?: '';

        if (function_exists('transliterator_transliterate')) {
            $transliterated = transliterator_transliterate('Any-Latin; Latin-ASCII', $candidate);
            if (is_string($transliterated)) $candidate = $transliterated;
        } elseif (function_exists('iconv')) {
            $transliterated = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $candidate);
            if (is_string($transliterated)) $candidate = $transliterated;
        }

        $candidate = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $candidate) ?? '';
        $candidate = trim(substr($candidate, 0, 30), '_-');
        return strlen($candidate) >= 3 ? $candidate : 'GoogleUser';
    }

    private static function uniquePseudo(Database $db, string $base, int $exceptUserId = 0): string
    {
        for ($suffix = 1; $suffix <= 100000; $suffix++) {
            $ending = $suffix === 1 ? '' : '_' . $suffix;
            $pseudo = substr($base, 0, 30 - strlen($ending)) . $ending;
            if (strcasecmp($pseudo, 'Dono0530') === 0) continue;
            $existing = $db->fetchOne(
                'SELECT id FROM users WHERE pseudo = ? AND id != ? LIMIT 1',
                [$pseudo, $exceptUserId]
            );
            if ($existing === null) return $pseudo;
        }
        throw new RuntimeException('Impossible de choisir un pseudo CloudDrop disponible.');
    }

    /** Met à jour une fois l'ancien alias automatique et importe la photo si aucun avatar CloudDrop n'existe. */
    private static function syncGoogleProfile(array $user, array $claims): array
    {
        $userId = (int)($user['id'] ?? 0);
        if ($userId <= 0) return $user;

        try {
            $db = Database::getInstance();
            $current = $db->fetchOne('SELECT pseudo, avatar_filename FROM users WHERE id = ? LIMIT 1', [$userId]);
            if ($current === null) return $user;

            $pseudo = (string)$current['pseudo'];
            if (preg_match('/^[A-Za-z0-9_-]{1,15}_[A-F0-9]{16}$/D', $pseudo) === 1) {
                try {
                    $googlePseudo = self::uniquePseudo($db, self::pseudoBase($claims), $userId);
                    if ($googlePseudo !== $pseudo
                        && $db->execute('UPDATE users SET pseudo = ? WHERE id = ? AND pseudo = ?', [$googlePseudo, $userId, $pseudo]) > 0) {
                        $pseudo = $googlePseudo;
                    }
                } catch (Throwable) {
                    error_log('CloudDrop Google display-name sync failed.');
                }
            }

            $storedAvatar = is_string($current['avatar_filename'] ?? null) && $current['avatar_filename'] !== ''
                ? (string)$current['avatar_filename']
                : null;
            if (!Avatar::validFilename($storedAvatar) && is_string($claims['picture'] ?? null)) {
                $newAvatar = Avatar::importGooglePhoto($claims['picture']);
                if ($newAvatar !== null) {
                    try {
                        if ($storedAvatar === null) {
                            $updated = $db->execute(
                                "UPDATE users SET avatar_filename = ? WHERE id = ? AND (avatar_filename IS NULL OR avatar_filename = '')",
                                [$newAvatar, $userId]
                            );
                        } else {
                            $updated = $db->execute(
                                'UPDATE users SET avatar_filename = ? WHERE id = ? AND avatar_filename = ?',
                                [$newAvatar, $userId, $storedAvatar]
                            );
                        }
                        if ($updated === 0) Avatar::delete($newAvatar);
                    } catch (Throwable) {
                        Avatar::delete($newAvatar);
                        error_log('CloudDrop Google avatar sync failed.');
                    }
                }
            }

            if (Auth::isLoggedIn() && (int)($_SESSION['user_id'] ?? 0) === $userId) {
                $_SESSION['username'] = $pseudo;
            }
            return array_replace($user, ['pseudo' => $pseudo]);
        } catch (Throwable) {
            error_log('CloudDrop Google profile sync failed.');
            return $user;
        }
    }

    /** @return array<string,mixed> */
    private static function getJwks(bool $forceRefresh = false): array
    {
        if (!$forceRefresh && self::$memoryJwks !== null && self::$memoryJwksExpiresAt > time()) {
            return self::$memoryJwks;
        }
        if (!$forceRefresh) {
            $fileCache = self::readJwksCache();
            if ($fileCache !== null) {
                self::$memoryJwks = $fileCache['jwks'];
                self::$memoryJwksExpiresAt = $fileCache['expires_at'];
                return self::$memoryJwks;
            }
        }

        $discovery = self::requestJson(self::DISCOVERY_ENDPOINT);
        if (($discovery['json']['issuer'] ?? null) !== 'https://accounts.google.com') {
            throw new RuntimeException('Configuration OpenID Google invalide.');
        }
        $jwksUri = $discovery['json']['jwks_uri'] ?? null;
        $uri = is_string($jwksUri) ? parse_url($jwksUri) : false;
        if (!is_array($uri) || ($uri['scheme'] ?? '') !== 'https'
            || strtolower((string)($uri['host'] ?? '')) !== 'www.googleapis.com'
            || ($uri['path'] ?? '') !== '/oauth2/v3/certs') {
            throw new RuntimeException('Adresse des clés OpenID Google invalide.');
        }

        $result = self::requestJson($jwksUri);
        if (!is_array($result['json']['keys'] ?? null) || $result['json']['keys'] === []) {
            throw new RuntimeException('Clés OpenID Google indisponibles.');
        }
        $maxAge = 3600;
        if (preg_match('/(?:^|,)\s*max-age=(\d+)/i', (string)($result['headers']['cache-control'] ?? ''), $matches)) {
            $maxAge = max(60, min(86400, (int)$matches[1]));
        }
        self::$memoryJwks = $result['json'];
        self::$memoryJwksExpiresAt = time() + $maxAge;
        self::writeJwksCache($result['json'], self::$memoryJwksExpiresAt);
        return self::$memoryJwks;
    }

    /** @return array{jwks:array<string,mixed>,expires_at:int}|null */
    private static function readJwksCache(): ?array
    {
        $path = self::jwksCachePath();
        if ($path === null || is_link($path) || !is_file($path)) return null;
        $json = @file_get_contents($path, false, null, 0, 65536);
        if (!is_string($json)) return null;
        try {
            $cache = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($cache) && is_int($cache['expires_at'] ?? null)
            && $cache['expires_at'] > time() && is_array($cache['jwks']['keys'] ?? null)
            ? ['jwks' => $cache['jwks'], 'expires_at' => $cache['expires_at']]
            : null;
    }

    /** @param array<string,mixed> $jwks */
    private static function writeJwksCache(array $jwks, int $expiresAt): void
    {
        $path = self::jwksCachePath();
        if ($path === null) return;
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) return;
        @chmod($temporary, 0600);
        $writeSucceeded = false;
        try {
            $json = json_encode(['expires_at' => $expiresAt, 'jwks' => $jwks], JSON_THROW_ON_ERROR);
            $writeSucceeded = fwrite($handle, $json) === strlen($json) && fflush($handle);
        } catch (Throwable) {
            $writeSucceeded = false;
        } finally {
            fclose($handle);
        }
        if (!$writeSucceeded) {
            @unlink($temporary);
            return;
        }
        if (!@rename($temporary, $path)) @unlink($temporary);
        else @chmod($path, 0600);
    }

    private static function jwksCachePath(): ?string
    {
        if (!defined('TEMP_DIR')) return null;
        $directory = rtrim((string)TEMP_DIR, DIRECTORY_SEPARATOR);
        if ($directory === '' || is_link($directory) || !is_dir($directory) || !is_writable($directory)) return null;
        $resolved = realpath($directory);
        $webRoot = defined('ABSPATH') ? realpath((string)ABSPATH) : false;
        if ($resolved === false || $webRoot === false
            || stripos(rtrim($resolved, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, rtrim($webRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) === 0) {
            return null;
        }
        return $directory . DIRECTORY_SEPARATOR . self::JWKS_CACHE_FILE;
    }

    /** @return array{json:array<string,mixed>,headers:array<string,string>} */
    private static function requestJson(string $url, ?array $form = null, array $requestHeaders = []): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('L’extension PHP cURL est requise pour Google.');
        $headers = [];
        $handle = curl_init($url);
        if ($handle === false) throw new RuntimeException('Connexion au service Google impossible.');
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $requestHeaders),
            CURLOPT_USERAGENT => 'CloudDrop Google OpenID Connect',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $length = strlen($line);
                $separator = strpos($line, ':');
                if ($separator !== false) $headers[strtolower(trim(substr($line, 0, $separator)))] = trim(substr($line, $separator + 1));
                return $length;
            },
        ];
        if ($form !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
        }
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);
        if (!is_string($body) || strlen($body) > 65536 || $status !== 200) {
            if ($curlError !== '') error_log('CloudDrop Google OAuth HTTP request failed: ' . $curlError);
            throw new RuntimeException('Le service Google a refusé la demande.');
        }
        try {
            $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Réponse OpenID Google invalide.');
        }
        if (!is_array($json)) throw new RuntimeException('Réponse OpenID Google invalide.');
        return ['json' => $json, 'headers' => $headers];
    }

    private static function rsaPublicKeyFromJwk(array $jwk): OpenSSLAsymmetricKey
    {
        $modulus = self::base64UrlDecode((string)($jwk['n'] ?? ''));
        $exponent = self::base64UrlDecode((string)($jwk['e'] ?? ''));
        if (strlen($modulus) < 256 || strlen($modulus) > 1024 || $exponent === '') {
            throw new RuntimeException('Clé RSA Google invalide.');
        }

        $rsaKey = self::derSequence(self::derInteger($modulus) . self::derInteger($exponent));
        $rsaEncryptionOid = hex2bin('300d06092a864886f70d0101010500');
        if (!is_string($rsaEncryptionOid)) throw new RuntimeException('Impossible de lire la clé RSA.');
        $subjectPublicKeyInfo = self::derSequence($rsaEncryptionOid . self::der(0x03, "\0" . $rsaKey));
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($subjectPublicKeyInfo), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $publicKey = openssl_pkey_get_public($pem);
        if ($publicKey === false) throw new RuntimeException('Clé RSA Google invalide.');
        return $publicKey;
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '') $bytes = "\0";
        if ((ord($bytes[0]) & 0x80) !== 0) $bytes = "\0" . $bytes;
        return self::der(0x02, $bytes);
    }

    private static function derSequence(string $value): string
    {
        return self::der(0x30, $value);
    }

    private static function der(int $tag, string $value): string
    {
        $length = strlen($value);
        if ($length < 128) {
            $encodedLength = chr($length);
        } else {
            $bytes = '';
            for ($remaining = $length; $remaining > 0; $remaining >>= 8) $bytes = chr($remaining & 0xff) . $bytes;
            $encodedLength = chr(0x80 | strlen($bytes)) . $bytes;
        }
        return chr($tag) . $encodedLength . $value;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        if ($value === '' || !preg_match('/\A[A-Za-z0-9_-]+\z/D', $value)) {
            throw new RuntimeException('Encodage de jeton Google invalide.');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if (!is_string($decoded)) throw new RuntimeException('Encodage de jeton Google invalide.');
        return $decoded;
    }
}

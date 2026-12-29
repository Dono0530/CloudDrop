<?php
declare(strict_types=1);

/** Verification, recovery and account-security notifications. */
final class AccountMail
{
    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $email = trim($value);
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : null;
    }

    public static function lockKey(string $email): string
    {
        return 'account-email:' . strtolower(trim($email));
    }

    /** À vérifier sous le verrou de l’adresse, y compris pour les anciennes inscriptions. */
    public static function isTaken(string $email, int $exceptUser = 0, bool $includePending = true): bool
    {
        $db = Database::getInstance();
        if (Mailer::enabled() && $db->fetchOne('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1', [$email, $exceptUser])) return true;
        if ($db->fetchOne('SELECT user_id FROM oauth_accounts WHERE email = ? AND user_id <> ? LIMIT 1', [$email, $exceptUser])) return true;
        return Mailer::enabled() && $includePending && $db->fetchOne(
            "SELECT t.user_id FROM email_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.purpose = 'verify' AND t.email = ? AND t.user_id <> ?
               AND t.expires_at > NOW() AND t.session_version = u.session_version LIMIT 1",
            [$email, $exceptUser]
        ) !== null;
    }

    /** Dans une transaction, reprendre uniquement l’adresse attestée par le compte Google lié. */
    public static function syncVerifiedGoogleEmail(int $userId): bool
    {
        if (!Mailer::enabled()) return false;
        $db = Database::getInstance();
        $user = $db->fetchOne('SELECT email, email_verified_at FROM users WHERE id = ? FOR UPDATE', [$userId]);
        if ($user === null) return false;
        if ($user['email_verified_at'] !== null && $user['email'] !== null) return true;

        $google = $db->fetchOne(
            "SELECT email FROM oauth_accounts WHERE user_id = ? AND provider = 'google' AND email_verified = 1 FOR UPDATE",
            [$userId]
        );
        $email = self::normalize($google['email'] ?? null);
        if ($email === null || self::isTaken($email, $userId, false)) return false;
        $db->execute('UPDATE users SET email = ?, email_verified_at = NOW() WHERE id = ?', [$email, $userId]);
        $db->execute("DELETE FROM email_tokens WHERE user_id = ? AND purpose = 'verify' AND email = ?", [$userId, $email]);
        return true;
    }

    /** Rate limits persist across sessions. A lookup never reveals whether a user exists. */
    public static function allowDesktop(string $email): bool { return self::allow('desktop', $email); }

    private static function allow(string $scope, string $address): bool
    {
        $db = Database::getInstance();
        $keys = [
            hash('sha256', $scope . ':ip:' . clouddrop_client_ip()) => 10,
            hash('sha256', $scope . ':email:' . $address) => 3,
        ];
        $locks = DatabaseAdvisoryLock::acquire(array_keys($keys));
        if ($locks === null) return false;
        try {
            foreach ($keys as $key => $limit) {
                $row = $db->fetchOne('SELECT COUNT(*) AS n FROM email_attempts WHERE scope_hash = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)', [$key]);
                if ((int)$row['n'] >= $limit) return false;
            }
            foreach ($keys as $key => $limit) {
                $db->execute('INSERT INTO email_attempts (scope_hash, attempted_at) VALUES (?, NOW())', [$key]);
            }
            return true;
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
    }

    public static function requestVerification(int $userId, string $email, ?int $expectedVersion = null): bool
    {
        if (!Mailer::enabled()) return false;
        if (!self::allow('verify', $email)) return false;
        $db = Database::getInstance();
        $user = $db->fetchOne('SELECT id, email, email_verified_at, session_version FROM users WHERE id = ?', [$userId]);
        if ($user === null || ($expectedVersion !== null && (int)$user['session_version'] !== $expectedVersion)) return false;
        if ($user['email'] === $email && $user['email_verified_at'] !== null) return true;
        return self::issue($user, $email, 'verify');
    }

    public static function requestReset(string $email): void
    {
        if (!Mailer::enabled() || !self::allow('reset', $email)) return;
        $user = Database::getInstance()->fetchOne(
            "SELECT id, email, session_version FROM users WHERE email = ? AND email_verified_at IS NOT NULL AND password_auth_enabled = 1 AND role <> 'super_admin' AND id <> ?",
            [$email, SUPER_ADMIN_ID]
        );
        if ($user !== null) self::issue($user, $email, 'reset');
    }

    private static function issue(array $user, string $email, string $purpose): bool
    {
        $db = Database::getInstance();
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $ttlMinutes = $purpose === 'reset' ? 30 : 1440;
        $locks = $purpose === 'verify' ? DatabaseAdvisoryLock::acquire([self::lockKey($email)]) : [];
        if ($locks === null) return false;
        try {
            if ($purpose === 'verify' && self::isTaken($email, (int)$user['id'])) {
                throw new DomainException('Cette adresse e-mail est déjà utilisée par un autre compte.');
            }
            $db->execute(
                'INSERT INTO email_tokens (token_hash, user_id, purpose, email, session_version, expires_at) VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))
             ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), email = VALUES(email), session_version = VALUES(session_version), expires_at = VALUES(expires_at)',
                [$hash, $user['id'], $purpose, $email, $user['session_version'], $ttlMinutes]
            );
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }
        $link = rtrim(MAIL_SITE_URL, '/') . '/email?action=' . $purpose . '#' . $token;
        try {
            if ($purpose === 'verify') {
                Mailer::send($email, 'Confirmez votre adresse e-mail', 'Confirmez cette adresse pour votre compte CloudDrop. Le lien est valable 24 heures. Si vous n’êtes pas à l’origine de cette demande, ignorez ce message.', $link);
            } else {
                Mailer::send($email, 'Réinitialisez votre mot de passe', 'Une réinitialisation de mot de passe a été demandée pour votre compte CloudDrop. Le lien est valable 30 minutes. Si vous n’êtes pas à l’origine de cette demande, ignorez ce message.', $link);
            }
            return true;
        } catch (Throwable $e) {
            // Keep the token since a network interruption could follow acceptance.
            error_log('CloudDrop: échec de l’envoi du mail de compte.');
            return false;
        }
    }

    public static function consume(string $token, string $purpose, ?string $password = null): bool
    {
        if (!Mailer::enabled() || !in_array($purpose, ['verify', 'reset'], true) || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) return false;
        if ($purpose === 'reset' && ($password === null || strlen($password) > 72 || (function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password)) < 12)) return false;
        $db = Database::getInstance();
        $hash = hash('sha256', $token);
        $record = $db->fetchOne('SELECT user_id, email FROM email_tokens WHERE token_hash = ? AND purpose = ?', [$hash, $purpose]);
        if ($record === null) return false;
        $locks = DatabaseAdvisoryLock::acquire([self::lockKey($record['email'])]);
        if ($locks === null) return false;
        $pdo = $db->getPdo();
        try {
            $pdo->beginTransaction();
            $user = $db->fetchOne('SELECT id, email, email_verified_at, role, password_auth_enabled, session_version FROM users WHERE id = ? FOR UPDATE', [$record['user_id']]);
            $entry = $db->fetchOne('SELECT * FROM email_tokens WHERE token_hash = ? AND purpose = ? AND expires_at > NOW() FOR UPDATE', [$hash, $purpose]);
            if ($user === null || $entry === null || (string)$user['session_version'] !== (string)$entry['session_version']) {
                $pdo->rollBack();
                return false;
            }
            if ($purpose === 'verify') {
                if (self::isTaken($entry['email'], (int)$user['id'], false)) {
                    $pdo->rollBack();
                    return false;
                }
                $db->execute('UPDATE users SET email = ?, email_verified_at = NOW(), session_version = session_version + 1 WHERE id = ?', [$entry['email'], $user['id']]);
            } elseif ($purpose === 'reset' && $password !== null && $user['role'] !== 'super_admin'
                && (int)$user['id'] !== SUPER_ADMIN_ID && (int)$user['password_auth_enabled'] === 1
                && $user['email_verified_at'] !== null && $user['email'] === $entry['email']) {
                $db->execute('UPDATE users SET mdp = ?, session_version = session_version + 1 WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT, ['cost' => BCRYPT_COST]), $user['id']]);
            } else {
                $pdo->rollBack();
                return false;
            }
            $db->execute('DELETE FROM email_tokens WHERE user_id = ?', [$user['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('CloudDrop: échec de validation du jeton mail.');
            return false;
        } finally {
            DatabaseAdvisoryLock::release($locks);
        }

        if ($purpose === 'verify' && (int)($_SESSION['user_id'] ?? 0) === (int)$user['id']
            && (int)($_SESSION['session_version'] ?? -1) === (int)$user['session_version']) {
            $_SESSION['session_version']++;
            Auth::refreshSession();
        }
        if ($purpose === 'reset') {
            self::notify((int)$user['id'], 'Mot de passe réinitialisé', 'Le mot de passe de votre compte CloudDrop vient d’être réinitialisé. Si vous n’êtes pas à l’origine de cette action, contactez le support.');
        } elseif ($user['email_verified_at'] !== null && $user['email'] !== $entry['email']) {
            self::notifyAddress($user['email'], 'Adresse e-mail modifiée', 'L’adresse e-mail associée à votre compte CloudDrop a été modifiée. Si vous n’êtes pas à l’origine de cette action, contactez le support.');
        }
        return true;
    }

    public static function notify(int $userId, string $subject, string $message): void
    {
        if (!Mailer::enabled()) return;
        try {
            $user = Database::getInstance()->fetchOne('SELECT email FROM users WHERE id = ? AND email_verified_at IS NOT NULL', [$userId]);
            if ($user !== null) self::notifyAddress($user['email'], $subject, $message);
        } catch (Throwable $e) {
            error_log('CloudDrop: notification mail indisponible.');
        }
    }

    private static function notifyAddress(string $address, string $subject, string $message): void
    {
        try {
            Mailer::send($address, $subject, $message);
        } catch (Throwable $e) {
            error_log('CloudDrop: notification mail indisponible.');
        }
    }
}

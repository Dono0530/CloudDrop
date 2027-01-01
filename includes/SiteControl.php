<?php
/**
 * Contrôles globaux du service : bannissements, maintenance et disponibilité.
 */
require_once __DIR__ . '/../config/Database.php';

class SiteControl {
    private static ?array $settingsCache = null;
    private const DEFAULTS = [
        'maintenance_mode' => '0',
        'uploads_disabled' => '0',
        'downloads_disabled' => '0',
        'block_elevated_share_links' => '0',
        'maintenance_message' => 'Le service est temporairement indisponible pour maintenance.',
    ];

    public static function settings(): array {
        if (self::$settingsCache !== null) return self::$settingsCache;
        $values = self::DEFAULTS;
        try {
            $rows = Database::getInstance()->fetchAll('SELECT setting_key, setting_value FROM site_settings');
            foreach ($rows as $row) {
                if (array_key_exists($row['setting_key'], $values)) $values[$row['setting_key']] = (string)$row['setting_value'];
            }
        } catch (Throwable $e) {
            self::unavailable();
        }
        return self::$settingsCache = $values;
    }

    public function saveSettings(array $input): void {
        $allowed = ['maintenance_mode', 'uploads_disabled', 'downloads_disabled', 'block_elevated_share_links'];
        $db = Database::getInstance();
        foreach ($allowed as $key) {
            $value = !empty($input[$key]) ? '1' : '0';
            $db->execute(
                'INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                [$key, $value]
            );
        }
        $message = trim((string)($input['maintenance_message'] ?? ''));
        if ($message === '') $message = self::DEFAULTS['maintenance_message'];
        $message = substr($message, 0, 300);
        $db->execute(
            'INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            ['maintenance_message', $message]
        );
        self::$settingsCache = null;
    }

    public static function isUserBanned(int $userId): ?array {
        try {
            return Database::getInstance()->fetchOne(
                "SELECT is_banned, banned_until, ban_reason,
                        CASE WHEN banned_until IS NULL THEN NULL
                             ELSE GREATEST(TIMESTAMPDIFF(SECOND, NOW(), banned_until), 0) END AS ban_seconds_remaining
                 FROM users
                 WHERE id = ? AND NOT (id = ? AND role = 'super_admin') AND is_banned = 1 AND (banned_until IS NULL OR banned_until > NOW())",
                [$userId, SUPER_ADMIN_ID]
            );
        } catch (Throwable $e) {
            self::unavailable();
        }
    }

    private static function unavailable(): never {
        error_log('CloudDrop: security policy unavailable');
        if (PHP_SAPI === 'cli') throw new RuntimeException('Security policy unavailable');
        http_response_code(503);
        header('Cache-Control: no-store');
        header('Retry-After: 30');
        exit('Vérification de sécurité indisponible. Réessayez dans quelques instants.');
    }

    public static function banTimeRemaining(
        ?string $bannedUntil,
        ?int $remainingSeconds = null,
        ?string $displayUntil = null
    ): string {
        if ($bannedUntil === null || $bannedUntil === '') return 'sans date de fin';
        // Utilise la durée renvoyée par MySQL, la même horloge que celle du contrôle de bannissement.
        $seconds = $remainingSeconds ?? max(0, (Ui::timestamp($bannedUntil) ?? 0) - time());
        if ($seconds <= 0) return 'bannissement expiré';
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($days > 0) $parts[] = $days . ' j';
        if ($hours > 0) $parts[] = $hours . ' h';
        if ($minutes > 0 || !$parts) $parts[] = max(1, $minutes) . ' min';
        $endDate = $displayUntil ?? Ui::formatDate($bannedUntil, 'd/m/Y à H:i');
        return 'fin le ' . $endDate . ' · reste ' . implode(' ', $parts);
    }

    public static function formatBanMessage(array $ban, bool $includeReason = false): string {
        $until = $ban['banned_until'] ?? null;
        $message = $until === null
            ? 'Ce compte est suspendu sans date de fin.'
            : 'Ce compte est suspendu : ' . self::banTimeRemaining(
                (string)$until,
                isset($ban['ban_seconds_remaining']) ? (int)$ban['ban_seconds_remaining'] : null,
                $ban['ban_until_display'] ?? null
            ) . '.';
        if ($includeReason && !empty($ban['ban_reason'])) $message .= ' Motif : ' . (string)$ban['ban_reason'];
        return $message;
    }

    private static function refreshSessionRole(): void {
        if (empty($_SESSION['user_id'])) return;
        try {
            $user = Database::getInstance()->fetchOne(
                Mailer::enabled()
                    ? "SELECT pseudo, role, session_version,
                        (email IS NOT NULL AND email_verified_at IS NOT NULL OR EXISTS (
                            SELECT 1 FROM oauth_accounts a WHERE a.user_id = users.id
                            AND a.provider = 'google' AND a.email_verified = 1 AND a.email <> ''
                        )) AS verified FROM users WHERE id = ?"
                    : 'SELECT pseudo, role, session_version, 1 AS verified FROM users WHERE id = ?',
                [(int)$_SESSION['user_id']]
            );
        } catch (Throwable $e) {
            self::unavailable();
        }

        if (!$user || (int)$user['session_version'] !== (int)($_SESSION['session_version'] ?? 0)) {
            $_SESSION = [CSRF_TOKEN_NAME => bin2hex(random_bytes(32))];
            if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
            return;
        }
        $_SESSION['needs_email_verification'] = empty($user['verified']);
        $_SESSION['username'] = (string)$user['pseudo'];
        $role = (string)($user['role'] ?? 'user');
        if ($role === 'super_admin' && (int)$_SESSION['user_id'] !== SUPER_ADMIN_ID) $role = 'user';
        $_SESSION['user_role'] = in_array($role, ['admin', 'super_admin'], true) ? $role : 'user';
    }

    public static function enforceRequestPolicy(): void {
        if (defined('CLOUDDROP_INTERNAL_FINALIZER') && CLOUDDROP_INTERNAL_FINALIZER === true) return;
        self::refreshSessionRole();
        $path = $_SERVER['SCRIPT_NAME'] ?? '/';
        // Un administrateur banni doit perdre immédiatement ses droits ; seul le superadmin est exclu des bans.
        if (!empty($_SESSION['user_id']) && $_SESSION['user_role'] !== 'super_admin') {
            $ban = self::isUserBanned((int)$_SESSION['user_id']);
            if ($ban) {
                $banMessage = self::formatBanMessage($ban);
                $_SESSION = ['ban_notice' => $banMessage, CSRF_TOKEN_NAME => bin2hex(random_bytes(32))];
                if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
                if (!in_array($path, ['/auth/login.php', '/auth/logout.php', '/legal.php'], true)) {
                    self::deny(403, $banMessage);
                }
            }
        }

        if (!empty($_SESSION['needs_email_verification'])
            && !in_array($path, ['/auth/mail.php', '/auth/logout.php', '/legal.php'], true)) {
            header('Cache-Control: no-store');
            if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
                || str_starts_with($path, '/php/upload_') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                JsonResponse::error('Confirmez votre adresse e-mail avant de continuer.', 403);
                exit;
            }
            header('Location: /email?action=pending', true, 303);
            exit;
        }

        $isAdmin = in_array($_SESSION['user_role'] ?? '', ['admin', 'super_admin'], true);
        $settings = self::settings();
        // The desktop endpoint checks maintenance after verifying the device role.
        if (!$isAdmin && $path !== '/php/desktop.php' && $settings['maintenance_mode'] === '1'
            && !in_array($path, ['/auth/login.php', '/auth/logout.php', '/auth/mail.php', '/legal.php', '/error.php'], true)) {
            self::deny(503, $settings['maintenance_message']);
        }

        if (!$isAdmin && $settings['uploads_disabled'] === '1' && in_array($path, ['/admin/upload_chunk.php', '/php/upload_chunk.php'], true)) {
            self::deny(503, 'Les envois de fichiers sont temporairement désactivés.', true);
        }

        $downloadPath = in_array($path, [
            '/php/download_file.php', '/php/preview.php', '/php/preview_serve.php', '/php/share.php', '/php/share_preview.php',
        ], true) || ($path === '/php/actions.php' && isset($_GET['share']));
        if (!$isAdmin && $settings['downloads_disabled'] === '1' && $downloadPath) {
            self::deny(503, 'Les téléchargements et aperçus de fichiers sont temporairement désactivés.', str_contains($path, 'actions.php'));
        }
    }

    private static function deny(int $status, string $message, bool $json = false): void {
        http_response_code($status);
        header('Retry-After: 300');
        if ($json || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            JsonResponse::error($message, $status);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            $safeMessage = Ui::escape($message);
            $isBan = $status === 403;
            $isDownloadsDisabled = $status === 503 && stripos($message, 'télécharg') !== false;
            $isUploadsDisabled = $status === 503 && stripos($message, 'envoi') !== false;
            if ($isBan) {
                $title = 'Compte suspendu';
                $icon = 'bi-person-lock';
            } elseif ($isDownloadsDisabled) {
                $title = 'Téléchargements et aperçus désactivés';
                $icon = 'bi-cloud-slash';
            } elseif ($isUploadsDisabled) {
                $title = 'Envois temporairement désactivés';
                $icon = 'bi-cloud-arrow-up';
            } else {
                $title = 'Maintenance en cours';
                $icon = 'bi-tools';
            }
            $safeTitle = Ui::escape($title);
            $target = $isBan ? '/connexion' : ($isDownloadsDisabled ? '/fichiers' : '/');
            $linkLabel = $isBan ? 'Retour à la connexion' : ($isDownloadsDisabled ? 'Retour aux fichiers' : 'Retour à l’accueil');
            $safeTarget = Ui::escape($target);
            $safeLinkLabel = Ui::escape($linkLabel);
            $safeIcon = Ui::escape($icon);
            ob_start();
            require __DIR__ . '/SiteHeader.php';
            $sharedHeader = ob_get_clean();
            ob_start();
            require __DIR__ . '/SiteFooter.php';
            $sharedFooter = ob_get_clean();
            echo '<!doctype html>
<html lang="fr" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
 ' . Ui::themeBootstrap() . '
<meta name="robots" content="noindex,nofollow">
<title>' . $status . ' · ' . $safeTitle . ' - CloudDrop</title>
<link rel="stylesheet" href="' . Ui::asset('/assets/vendor/bootstrap/bootstrap.min.css') . '">
<link rel="stylesheet" href="' . Ui::asset('/css/modern.css') . '">
<link rel="stylesheet" href="' . Ui::asset('/assets/vendor/bootstrap-icons/bootstrap-icons.min.css') . '">
<style>
.service-error-page{min-height:100vh;display:flex;flex-direction:column;padding:0;background:radial-gradient(ellipse at 12% 0%,rgba(99,102,241,.16),transparent 42%),radial-gradient(ellipse at 100% 100%,rgba(6,182,212,.13),transparent 40%),var(--light,#f8fafc);color:var(--text,#1e293b);font-family:Inter,system-ui,sans-serif}
.service-error-card{width:min(calc(100% - 32px),650px);margin:auto;padding:clamp(28px,6vw,52px);border:1px solid var(--border,#e2e8f0);border-radius:24px;background:rgba(255,255,255,.92);box-shadow:0 24px 70px rgba(15,23,42,.12);text-align:center}
.service-error-logo{display:inline-flex;align-items:center;gap:9px;margin-bottom:32px;color:#6366f1;font-size:1rem;font-weight:750}
.service-error-icon{width:76px;height:76px;margin:0 auto 20px;display:grid;place-items:center;border-radius:24px;background:linear-gradient(135deg,#6366f1,#06b6d4);color:white;font-size:30px;box-shadow:0 12px 28px rgba(99,102,241,.25)}
.service-error-code{margin:0;color:#6366f1;font-size:clamp(3.5rem,12vw,6rem);font-weight:850;line-height:1;letter-spacing:-.07em}
.service-error-card h1{margin:18px 0 10px;font-size:clamp(1.35rem,4vw,1.8rem);font-weight:750}
.service-error-card p{max-width:490px;margin:0 auto 26px;color:var(--text-muted,#64748b);line-height:1.75}
.service-error-actions{display:flex;justify-content:center;gap:10px;flex-wrap:wrap}
.service-error-actions a{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:11px 17px;border-radius:11px;text-decoration:none;font-weight:650}
.service-error-primary{color:#fff;background:linear-gradient(135deg,#4f46e5,#6366f1)}
.service-error-secondary{color:var(--text,#1e293b);border:1px solid var(--border,#e2e8f0);background:transparent}
.service-error-footer{margin-top:28px;color:var(--text-muted,#94a3b8);font-size:.82rem}
.service-error-footer a{color:#6366f1;text-decoration:none}
[data-theme="dark"] .service-error-page{background:radial-gradient(ellipse at 12% 0%,rgba(99,102,241,.20),transparent 42%),radial-gradient(ellipse at 100% 100%,rgba(6,182,212,.14),transparent 40%),#0f172a;color:#f1f5f9}
[data-theme="dark"] .service-error-card{background:rgba(30,41,59,.94);border-color:#334155}
[data-theme="dark"] .service-error-secondary{color:#f1f5f9;border-color:#475569}
</style>
</head>
<body class="service-error-page">' . $sharedHeader . "\n" . '
<main class="service-error-card">
<div class="service-error-icon" aria-hidden="true"><i class="bi ' . $safeIcon . '"></i></div>
<p class="service-error-code">' . $status . '</p>
<h1>' . $safeTitle . '</h1>
<p>' . $safeMessage . '</p>
<div class="service-error-actions">
<a class="service-error-primary" href="' . $safeTarget . '"><i class="bi bi-arrow-left"></i> ' . $safeLinkLabel . '</a>
<a class="service-error-secondary" href="/informations"><i class="bi bi-info-circle"></i> Informations du service</a>
</div>
</main>
<script src="' . Ui::asset('/js/theme.js') . '"></script>' . $sharedFooter . "\n" . '
</body>
</html>';
        }
        exit;
    }
}

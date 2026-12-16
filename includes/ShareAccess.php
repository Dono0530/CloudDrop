<?php
declare(strict_types=1);

final class ShareAccess
{
    // Called only after password_verify. Bind each grant to this version of the link.
    public static function grant(array $share): void
    {
        $_SESSION['share_link_access'][(int)$share['id']] = [
            'expires' => time() + 900,
            'version' => self::version($share),
        ];
    }

    public static function allowed(array $share): bool
    {
        if (!array_key_exists('password_hash', $share)) return false;
        if ($share['password_hash'] === null) return true;
        $id = (int)$share['id'];
        $grant = $_SESSION['share_link_access'][$id] ?? null;
        if (is_array($grant) && ($grant['expires'] ?? 0) > time()
            && is_string($grant['version'] ?? null)
            && hash_equals(self::version($share), $grant['version'])) return true;
        unset($_SESSION['share_link_access'][$id]);
        return false;
    }

    // Une URL technique ouverte directement doit d’abord présenter la notice du lien.
    public static function markNoticeDisplayed(array $share): void
    {
        $notices = $_SESSION['share_access_notices'] ?? [];
        $id = (int)$share['id'];
        unset($notices[$id]);
        $notices[$id] = self::version($share);
        $_SESSION['share_access_notices'] = array_slice($notices, -32, null, true);
    }

    public static function requireNotice(array $share): void
    {
        if (($_SESSION['share_access_notices'][(int)$share['id']] ?? null) === self::version($share)) return;
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('Location: /php/share.php?token=' . rawurlencode($share['token']), true, 303);
        exit;
    }

    private static function version(array $share): string
    {
        return hash('sha256', $share['token'] . "\0" . $share['password_hash']);
    }
}

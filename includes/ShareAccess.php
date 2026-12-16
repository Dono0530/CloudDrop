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

    private static function version(array $share): string
    {
        return hash('sha256', $share['token'] . "\0" . $share['password_hash']);
    }
}

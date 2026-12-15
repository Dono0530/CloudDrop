<?php
declare(strict_types=1);

/** Short-lived, session-scoped grants that also allow ranged download requests. */
final class DownloadConfirmation
{
    public static function issue(string $kind, string $resource): string
    {
        $token = bin2hex(random_bytes(32));
        if (!isset($_SESSION['download_confirmations']) || !is_array($_SESSION['download_confirmations'])) {
            $_SESSION['download_confirmations'] = [];
        }
        foreach ($_SESSION['download_confirmations'] as $knownToken => $grant) {
            if (!is_array($grant) || (int)($grant['expires_at'] ?? 0) <= time()) unset($_SESSION['download_confirmations'][$knownToken]);
        }
        $_SESSION['download_confirmations'][$token] = [
            'scope' => $kind . ':' . hash('sha256', $resource),
            'expires_at' => time() + 300,
        ];
        if (count($_SESSION['download_confirmations']) > 8) {
            $_SESSION['download_confirmations'] = array_slice($_SESSION['download_confirmations'], -8, null, true);
        }
        return $token;
    }

    public static function valid(string $token, string $kind, string $resource): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return false;
        $grant = $_SESSION['download_confirmations'][$token] ?? null;
        return is_array($grant)
            && (int)($grant['expires_at'] ?? 0) > time()
            && is_string($grant['scope'] ?? null)
            && hash_equals($kind . ':' . hash('sha256', $resource), $grant['scope']);
    }

}

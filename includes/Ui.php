<?php
declare(strict_types=1);

/** Petits utilitaires HTML partagés par les pages CloudDrop. */
final class Ui
{
    public static function actionError(Throwable $error): string
    {
        // FileManager uses plain Exception for user-facing validation messages.
        if ($error::class === Exception::class) return $error->getMessage();
        error_log('CloudDrop action failed: ' . $error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
        return 'L’opération a échoué. Réessayez dans un instant.';
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function permissionChoices(string $current = 'read'): string
    {
        $choices = '<div class="permission-choices" role="group" aria-label="Droits accordés">';
        foreach (['read' => ['eye', 'Lecture seule'], 'write' => ['pencil-square', 'Lecture et écriture']] as $value => [$icon, $label]) {
            $choices .= '<label><input type="radio" name="permission" required value="' . $value . '"'
                . ($value === $current ? ' checked' : '') . '><span><i class="bi bi-' . $icon
                . '" aria-hidden="true"></i>' . $label . '</span></label>';
        }
        return $choices . '</div>';
    }

    public static function cspNonceAttribute(): string
    {
        return defined('CSP_NONCE') ? ' nonce="' . self::escape(CSP_NONCE) . '"' : '';
    }

    public static function asset(string $path): string
    {
        $relative = ltrim($path, '/');
        if ($relative === '' || str_contains($relative, '..') || !preg_match('~\A[A-Za-z0-9_./-]+\z~', $relative)) {
            throw new InvalidArgumentException('Chemin de ressource invalide.');
        }
        $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $version = is_file($file) ? (string)filemtime($file) : '1';
        return '/' . $relative . '?v=' . rawurlencode($version);
    }

    /** Applique le thème mémorisé avant le premier rendu pour éviter le flash blanc. */
    public static function themeBootstrap(): string
    {
        return '<link rel="icon" href="' . self::asset('/assets/stack.svg') . '"><meta name="color-scheme" content="light dark">'
            . '<script' . self::cspNonceAttribute() . '>(function(){try{var t=localStorage.getItem("theme");'
            . 'if(t==="dark"||(!t&&window.matchMedia("(prefers-color-scheme: dark)").matches))'
            . '{document.documentElement.setAttribute("data-theme","dark");}}catch(e){}})();</script>';
    }

    public static function formatDate(?string $value, string $format = 'd/m/Y H:i'): string
    {
        $date = self::databaseDate($value);
        return $date === null ? '-' : $date->setTimezone(new DateTimeZone('Europe/Paris'))->format($format);
    }

    public static function timestamp(?string $value): ?int
    {
        return self::databaseDate($value)?->getTimestamp();
    }

    private static function databaseDate(?string $value): ?DateTimeImmutable
    {
        if ($value === null || trim($value) === '') return null;
        try {
            return new DateTimeImmutable(trim($value), new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    public static function setFlash(string $type, string $message): void
    {
        if (!in_array($type, ['success', 'error'], true)) {
            throw new InvalidArgumentException('Type de message temporaire invalide.');
        }
        $_SESSION['flash_' . $type] = $message;
    }

    /** @return array{success:string,error:string} */
    public static function consumeFlash(): array
    {
        $messages = [
            'success' => (string)($_SESSION['flash_success'] ?? ''),
            'error' => (string)($_SESSION['flash_error'] ?? ''),
        ];
        unset($_SESSION['flash_success'], $_SESSION['flash_error']);
        return $messages;
    }

    public static function renderFlashMessages(): string
    {
        $messages = self::consumeFlash();
        $html = '';
        foreach (['success' => 'success', 'error' => 'danger'] as $key => $style) {
            if ($messages[$key] === '') continue;
            $icon = $key === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill';
            $role = $key === 'success' ? 'status' : 'alert';
            $html .= '<div class="alert-modern alert-' . $style . '-modern fade-in" role="' . $role . '"><i class="bi ' . $icon . '" aria-hidden="true"></i> '
                . self::escape($messages[$key]) . '</div>';
        }
        return $html;
    }
}

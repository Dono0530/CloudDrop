<?php
declare(strict_types=1);

/** Format unique des réponses JSON CloudDrop. */
final class JsonResponse
{
    /** @param array<string,mixed> $payload */
    public static function send(array $payload, int $status = 200): never
    {
        if (!array_key_exists('success', $payload)) $payload['success'] = false;
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        exit;
    }

    /** @param array<string,mixed> $data */
    public static function success(array $data = [], int $status = 200): never
    {
        self::send(['success' => true] + $data, $status);
    }

    /** @param array<string,mixed> $extra */
    public static function error(string $message, int $status = 400, array $extra = []): never
    {
        self::send(['success' => false, 'error' => $message] + $extra, $status);
    }
}

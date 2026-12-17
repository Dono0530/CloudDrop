<?php
declare(strict_types=1);

/** Submit transactional messages through the dedicated Stalwart JMAP account. */
final class Mailer
{
    private const MAIL = 'urn:ietf:params:jmap:mail';
    private const SUBMISSION = 'urn:ietf:params:jmap:submission';

    public static function enabled(): bool
    {
        return defined('MAIL_ENABLED') && MAIL_ENABLED;
    }

    public static function send(string $recipient, string $subject, string $message, ?string $link = null): void
    {
        if (!self::enabled() || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Messagerie indisponible.');
        }
        $url = rtrim(MAIL_JMAP_URL, '/');
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Une connexion HTTPS à Stalwart est nécessaire.');
        }
        $password = @file_get_contents(MAIL_PASSWORD_FILE);
        if ($password === false || trim($password) === '') throw new RuntimeException('Identifiants mail indisponibles.');
        $credentials = MAIL_ADDRESS . ':' . trim($password);

        $session = self::request($url . '/jmap/session', $credentials);
        $account = $session['primaryAccounts'][self::MAIL] ?? null;
        if (!is_string($account)) throw new RuntimeException('Compte JMAP indisponible.');
        // Keep credentials on the explicitly configured HTTPS origin.
        $api = $url . '/jmap/';
        $result = self::call($api, $credentials, [
            ['Mailbox/get', ['accountId' => $account, 'properties' => ['id', 'role']], 'mailboxes'],
            ['Identity/get', ['accountId' => $account], 'identities'],
        ]);
        $folders = [];
        foreach ($result['mailboxes']['list'] ?? [] as $folder) {
            if (is_string($folder['role'] ?? null)) $folders[$folder['role']] = $folder['id'];
        }
        $identity = null;
        foreach ($result['identities']['list'] ?? [] as $item) {
            if (strcasecmp((string)($item['email'] ?? ''), MAIL_ADDRESS) === 0) $identity = $item['id'];
        }
        if (!isset($folders['drafts'], $folders['sent']) || !is_string($identity)) {
            throw new RuntimeException('Identité ou dossiers mail indisponibles.');
        }

        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $plain = $message . ($link === null ? '' : "\n\n" . $link) . "\n\nL’équipe CloudDrop";
        $html = '<div style="font-family:Arial,sans-serif;background:#f4f6fa;padding:24px;color:#17233c">'
            . '<div style="max-width:560px;margin:auto;background:#fff;padding:32px;border-radius:16px">'
            . '<p style="font-weight:bold;font-size:23px;color:#3459c9">CloudDrop</p>'
            . '<h1 style="font-size:23px">' . $escape($subject) . '</h1><p style="line-height:1.6">'
            . nl2br($escape($message)) . '</p>'
            . ($link === null ? '' : '<p><a style="display:inline-block;background:#3459c9;color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none" href="' . $escape($link) . '">Continuer sur CloudDrop</a></p><p style="font-size:12px;overflow-wrap:anywhere">' . $escape($link) . '</p>')
            . '<p style="color:#59677c">L’équipe CloudDrop</p></div></div>';

        $result = self::call($api, $credentials, [
            ['Email/set', ['accountId' => $account, 'create' => ['message' => [
                'mailboxIds' => [$folders['drafts'] => true], 'keywords' => ['$draft' => true],
                'from' => [['name' => 'CloudDrop', 'email' => MAIL_ADDRESS]],
                'to' => [['email' => $recipient]], 'subject' => $subject,
                'textBody' => [['partId' => 'text', 'type' => 'text/plain']],
                'htmlBody' => [['partId' => 'html', 'type' => 'text/html']],
                'bodyValues' => ['text' => ['value' => $plain], 'html' => ['value' => $html]],
            ]]], 'draft'],
            ['EmailSubmission/set', [
                'accountId' => $account,
                'create' => ['send' => ['emailId' => '#message', 'identityId' => $identity]],
                'onSuccessUpdateEmail' => ['#send' => [
                    'mailboxIds/' . $folders['drafts'] => null,
                    'mailboxIds/' . $folders['sent'] => true,
                    'keywords/$draft' => null,
                ]],
            ], 'submission'],
        ]);
        if (!isset($result['submission']['created']['send']['id'])) {
            throw new RuntimeException('Stalwart a refusé la soumission du message.');
        }
    }

    private static function call(string $url, string $credentials, array $calls): array
    {
        $response = self::request($url, $credentials, [
            'using' => ['urn:ietf:params:jmap:core', self::MAIL, self::SUBMISSION],
            'methodCalls' => $calls,
        ]);
        $results = [];
        foreach ($response['methodResponses'] ?? [] as [$name, $value, $id]) {
            if ($name !== 'error' && !isset($results[$id])) $results[$id] = $value;
        }
        // The implicit Email/set after a successful submission uses the same
        // call ID; preserve the primary EmailSubmission/set response.
        return $results;
    }

    private static function request(string $url, string $credentials, ?array $payload = null): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $credentials, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        ]);
        if ($payload !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if (!is_string($body) || $status !== 200) throw new RuntimeException('Échec de la communication avec Stalwart.');
        return json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    }
}

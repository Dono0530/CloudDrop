<?php
declare(strict_types=1);

/** Exception distincte afin de ne jamais confondre un malware avec une panne de l'antivirus. */
final class MalwareDetectedException extends RuntimeException {}

/** Client minimal, sans shell, pour l'analyse ClamAV/clamd en flux. */
final class VirusScanner
{
    /** @var resource */
    private $socket;

    /** @param resource $socket */
    private function __construct($socket)
    {
        $this->socket = $socket;
    }

    public static function isEnabled(): bool
    {
        return defined('ANTIVIRUS_ENABLED') && ANTIVIRUS_ENABLED === true;
    }

    public static function maximumScannableBytes(): int
    {
        $configured = defined('ANTIVIRUS_MAX_SCAN_BYTES') ? (int)ANTIVIRUS_MAX_SCAN_BYTES : MAX_FILE_SIZE;
        return max(1, min(MAX_FILE_SIZE, $configured));
    }

    public static function start(): ?self
    {
        if (!self::isEnabled()) return null;

        $address = defined('ANTIVIRUS_SOCKET') ? trim((string)ANTIVIRUS_SOCKET) : '';
        if ($address === '') throw new RuntimeException('Socket ClamAV non configurée.');
        $connectTimeout = max(1, min(30, (int)(defined('ANTIVIRUS_CONNECT_TIMEOUT') ? ANTIVIRUS_CONNECT_TIMEOUT : 3)));
        $socket = @stream_socket_client($address, $errorNumber, $errorMessage, $connectTimeout, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) {
            throw new RuntimeException('Connexion ClamAV impossible (' . (int)$errorNumber . ').');
        }
        stream_set_timeout($socket, max(1, min(300, (int)(defined('ANTIVIRUS_TIMEOUT') ? ANTIVIRUS_TIMEOUT : 30))));
        try {
            self::writeAll($socket, "zINSTREAM\0");
        } catch (Throwable $e) {
            fclose($socket);
            throw $e;
        }
        return new self($socket);
    }

    /** Envoie les blocs au fil de l'assemblage : aucune copie en clair n'est créée. */
    public function write(string $content): void
    {
        $length = strlen($content);
        for ($offset = 0; $offset < $length; $offset += 1048576) {
            $chunk = substr($content, $offset, 1048576);
            self::writeAll($this->socket, pack('N', strlen($chunk)) . $chunk);
        }
    }

    /** Termine l'analyse et refuse toute réponse ambigüe, y compris une panne de ClamAV. */
    public function finish(): void
    {
        try {
            self::writeAll($this->socket, pack('N', 0));
            $reply = '';
            while (!feof($this->socket)) {
                $part = fread($this->socket, 8192);
                if ($part === false) throw new RuntimeException('Réponse ClamAV illisible.');
                if ($part === '') {
                    $metadata = stream_get_meta_data($this->socket);
                    if (!empty($metadata['timed_out'])) throw new RuntimeException('ClamAV a dépassé le délai imparti.');
                    break;
                }
                $reply .= $part;
                if (strlen($reply) > 65536) throw new RuntimeException('Réponse ClamAV invalide.');
            }
        } finally {
            if (is_resource($this->socket)) fclose($this->socket);
        }

        if (stripos($reply, ' FOUND') !== false) {
            throw new MalwareDetectedException('Le fichier a été signalé par ClamAV.');
        }
        if (!preg_match('/(?:^|[\0\r\n])stream:\s+OK(?:[\0\r\n]|$)/i', $reply)) {
            throw new RuntimeException('Réponse ClamAV invalide.');
        }
    }

    public function abort(): void
    {
        if (is_resource($this->socket)) fclose($this->socket);
    }

    /** @param resource $socket */
    private static function writeAll($socket, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($socket, substr($data, $offset));
            if (!is_int($written) || $written <= 0) throw new RuntimeException('Transmission ClamAV interrompue.');
            $offset += $written;
        }
    }
}

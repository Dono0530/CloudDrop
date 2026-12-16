<?php
declare(strict_types=1);

final class ScanDeferred extends RuntimeException {}

final class FileScan
{
    public const MAX_BYTES = 2047 * 1048576;

    public static function readable(array $file, int $userId, bool $attachment): bool
    {
        return self::clean($file) || ($attachment && self::ownerOnly($file, $userId));
    }

    public static function clean(array $file): bool
    {
        return ($file['scan_status'] ?? null) === 'clean';
    }

    // Only the uploader may recover an unscannable large/encrypted file, as an attachment.
    public static function ownerOnly(array $file, int $userId): bool
    {
        return $userId > 0 && (int)($file['user_id'] ?? 0) === $userId
            && ($file['scan_status'] ?? null) === 'limited';
    }

    public static function shareable(array $file): bool
    {
        return self::clean($file) && (($file['risk_level'] ?? 'elevated') === 'normal'
            || SiteControl::settings()['block_elevated_share_links'] === '0');
    }

    public static function label(array $file): string
    {
        return match ($file['scan_status'] ?? '') {
            'clean' => 'ClamAV · Aucune menace détectée',
            'infected' => 'En quarantaine · Menace détectée',
            'limited' => 'Analyse incomplète · Téléchargement réservé au propriétaire',
            'error' => 'Analyse indisponible · Nouvelle tentative prévue',
            default => 'Analyse antivirus en attente',
        };
    }

    public static function verdict(string $reply): string
    {
        if ($reply === 'stream: OK') return 'clean';
        if (preg_match('/^stream: Heuristics\.(Limits\.Exceeded|Encrypted)\.[^\r\n]+ FOUND$/D', $reply)) return 'limited';
        if (preg_match('/^stream: .+ FOUND$/D', $reply)) return 'infected';
        throw new RuntimeException('Unexpected antivirus response');
    }

    private static function send($socket, string $data): void
    {
        $offset = 0;
        while ($offset < strlen($data)) {
            $n = fwrite($socket, substr($data, $offset));
            if (!$n) throw new RuntimeException('Antivirus stream interrupted');
            $offset += $n;
        }
    }

    public static function inspect(iterable $blocks, int $size): string
    {
        if (PHP_SAPI !== 'cli' || $size < 1) throw new RuntimeException('Invalid scan request');
        if ($size > self::MAX_BYTES) return 'limited';
        $socket = stream_socket_client('unix:///run/clamav/clamd.sock', $errno, $errstr, 5);
        if (!$socket) throw new RuntimeException('Antivirus unavailable');
        try {
            stream_set_timeout($socket, 360);
            self::send($socket, "zINSTREAM\0");
            $remaining = $size;
            foreach ($blocks as $block) {
                $length = strlen($block);
                if (!$length || $length > $remaining) throw new RuntimeException('Invalid block');
                self::send($socket, pack('N', $length) . $block);
                $remaining -= $length;
            }
            if ($remaining !== 0) throw new RuntimeException('Truncated antivirus stream');
            self::send($socket, pack('N', 0));
            $reply = '';
            while (strlen($reply) < 1024) {
                $part = fread($socket, 1024);
                if ($part === false || $part === '') break;
                $reply .= $part;
                if (str_ends_with($reply, "\0")) return self::verdict(substr($reply, 0, -1));
            }
            throw new RuntimeException('Incomplete antivirus response');
        } finally {
            fclose($socket);
        }
    }

    // The chunk handler already touches its .meta file before reading each body.
    // Observe it without taking any upload locks or writing to the upload path.
    public static function uploading(): bool
    {
        clearstatcache();
        foreach (glob(rtrim(TEMP_DIR, '/\\') . '/*.meta') ?: [] as $meta) {
            if (@filemtime($meta) > time() - 5) return true;
        }
        return false;
    }

    public static function blocks(array $file, string $path, int $size): Generator
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
        $nextCheck = 0;
        for ($start = 0; $start < $size; $start += 1048576) {
            if (hrtime(true) >= $nextCheck) {
                // Yield promptly to an upload that started after this scan. Close
                // incomplete streams before clamd's timeout and retry next minute.
                $until = hrtime(true) + 30000000000;
                while (self::uploading()) {
                    if (hrtime(true) >= $until) throw new ScanDeferred();
                    usleep(250000);
                }
                $nextCheck = hrtime(true) + 100000000;
            }
            $end = min($size, $start + 1048576) - 1;
            $out = fopen('php://memory', 'w+b');
            try {
                FileStream::streamRange($file, $path, $start, $end, $out);
                rewind($out);
                $block = stream_get_contents($out);
                if (strlen($block) !== $end - $start + 1) throw new RuntimeException('Incomplete file');
                yield $block;
            } finally {
                fclose($out);
            }
        }
    }
}

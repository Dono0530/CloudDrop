<?php
declare(strict_types=1);

/** Single-host signalling. No file names or file contents in this store. */
final class PeerRooms
{
    public function __construct(private string $dir) {}

    public function request(array $in, int $user, int $now): array
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700) && !is_dir($this->dir)) {
            throw new RuntimeException('Signalisation indisponible');
        }
        $lock = fopen($this->dir.'/rooms.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Verrou indisponible');
        }
        try {
            $path = $this->dir.'/rooms.json';
            $rooms = is_file($path) ? json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR) : [];
            $active = array_filter($rooms, fn($r) => $r['until'] > $now && $r['seen'] > $now - 60);
            $result = $this->update($active, $in, $user, $now);
            if ($rooms !== $active) {
                $json = json_encode($active, JSON_THROW_ON_ERROR);
                if (file_put_contents($path.'.new', $json) !== strlen($json) || !rename($path.'.new', $path)) {
                    throw new RuntimeException('Écriture impossible');
                }
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }

    private function update(array &$rooms, array $in, int $user, int $now): array
    {
        $op = $in['op'] ?? '';
        if ($op === 'create') {
            if (!$user) return ['error' => 403];
            if (count($rooms) >= 64 || count(array_filter($rooms, fn($r) => $r['owner'] === $user)) >= 3) {
                return ['error' => 429];
            }
            $room = bin2hex(random_bytes(32));
            $key = bin2hex(random_bytes(32));
            $rooms[hash('sha256', $room)] = [
                'owner' => $user, 'key' => hash('sha256', $key), 'seen' => $now,
                'until' => $now + 900, 'peers' => [],
            ];
            return compact('room', 'key');
        }

        $token = $in['room'] ?? null;
        if (!is_string($token)) return ['error' => 400];
        $id = hash('sha256', $token);
        if (!isset($rooms[$id])) return ['error' => 410];
        $room = &$rooms[$id];
        $peers = &$room['peers'];
        $sdp = $in['sdp'] ?? '';
        if (in_array($op, ['join', 'answer'], true)
            && (!is_string($sdp) || strlen($sdp) > 8192 || !str_starts_with($sdp, 'v=0')
                || !str_contains($sdp, 'm=application') || preg_match('/^m=(?:audio|video)/m', $sdp))) {
            return ['error' => 400];
        }
        if ($op === 'join') {
            if (count($peers) >= 4) return ['error' => 429];
            $ticket = bin2hex(random_bytes(32));
            $peers[hash('sha256', $ticket)] = ['offer' => $sdp];
            return compact('ticket');
        }
        if ($op === 'poll') {
            $ticket = $in['ticket'] ?? '';
            if (!is_string($ticket)) return ['error' => 400];
            $peer = hash('sha256', $ticket);
            if (!isset($peers[$peer])) return ['error' => 410];
            return ['answer' => $peers[$peer]['answer'] ?? null];
        }

        $key = $in['key'] ?? '';
        if ($room['owner'] !== $user || !is_string($key) || !hash_equals($room['key'], hash('sha256', $key))) {
            return ['error' => 403];
        }
        if ($op === 'close') {
            unset($rooms[$id]);
            return ['ok' => true];
        }
        if ($op === 'listen') {
            if ($room['seen'] < $now - 10) $room['seen'] = $now;
            return ['offers' => array_filter($peers, fn($p) => isset($p['offer']))];
        }
        $peer = $in['peer'] ?? '';
        if ($op !== 'answer' || !is_string($peer) || !isset($peers[$peer]['offer'])) return ['error' => 400];
        $peers[$peer] = ['answer' => $sdp];
        return ['ok' => true];
    }
}

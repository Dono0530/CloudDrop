<?php
declare(strict_types=1);

/** Gestion côté CloudDrop. Le service Rust ne crée aucun droit d’accès. */
final class SyncManager
{
    public function __construct(private Database $db, private int $uid, private int $version) {}

    private static function label(mixed $value): string
    {
        $text = is_string($value) ? trim($value) : '';
        if (!preg_match('/\A[^\p{C}]{1,80}\z/u', $text)) {
            throw new InvalidArgumentException('Saisissez un nom de 1 à 80 caractères.');
        }
        return $text;
    }

    private static function filename(mixed $value): ?string
    {
        if ($value === '') return null;
        $name = self::label($value);
        if (preg_match('~[\\\\/:*?"<>|]|[ .]$|^\.clouddrop-|^\.git$|^(con|nul|aux|prn|conin\$|conout\$|(?:com|lpt)[0-9¹²³]) *(?:\.|$)~iu', $name)) {
            throw new InvalidArgumentException('Indiquez un nom de fichier portable, sans chemin.');
        }
        return $name;
    }

    public function devices(): array
    {
        return $this->db->fetchAll('SELECT id,name,last_seen,session_version=? AS valid,
            last_seen >= UTC_TIMESTAMP()-INTERVAL 100 SECOND AS online
            FROM sync_devices WHERE user_id=? ORDER BY name', [$this->version, $this->uid]);
    }

    public function groups(): array
    {
        $groups = $this->db->fetchAll('SELECT g.id,g.name,g.file_name,
            (SELECT COUNT(*) FROM sync_entries e WHERE e.group_id=g.id AND e.deleted=0) AS files
            FROM sync_groups g WHERE g.user_id=? ORDER BY g.name', [$this->uid]);
        $members = [];
        foreach ($this->db->fetchAll('SELECT m.group_id,m.device_id,m.last_error,m.last_sync,
            (SELECT COUNT(*) FROM pending_sync p WHERE p.group_id=m.group_id AND p.device_id=m.device_id) AS pending
            FROM sync_members m WHERE m.user_id=?', [$this->uid]) as $row) {
            $members[$row['group_id']][$row['device_id']] = $row;
        }
        foreach ($groups as &$group) $group['members'] = $members[$group['id']] ?? [];
        return $groups;
    }

    public function change(array $form): ?string
    {
        $action = $form['action'] ?? '';
        if ($action === 'device') {
            $token = 'cds_' . bin2hex(random_bytes(32));
            $this->db->execute('INSERT INTO sync_devices(user_id,name,token_hash,session_version) VALUES(?,?,?,?)',
                [$this->uid, self::label($form['name'] ?? null), hash('sha256', $token), $this->version]);
            return $token;
        }
        $id = filter_var($form['id'] ?? null, FILTER_VALIDATE_INT);
        if ($action === 'revoke') {
            $this->db->execute('DELETE FROM sync_devices WHERE user_id=? AND id=?', [$this->uid, $id]);
            return null;
        }
        if ($action === 'delete') {
            $this->db->execute('DELETE FROM sync_groups WHERE user_id=? AND id=?', [$this->uid, $id]);
            return null;
        }
        if (!in_array($action, ['group', 'members', 'refresh'], true)) {
            throw new InvalidArgumentException('Action inconnue.');
        }
        $pdo = $this->db->getPdo();
        $pdo->beginTransaction();
        try {
            if ($action === 'group') {
                $id = (int)$this->db->insert('INSERT INTO sync_groups(user_id,name,file_name) VALUES(?,?,?)',
                    [$this->uid, self::label($form['name'] ?? null), self::filename($form['file'] ?? '')]);
            } elseif (!$this->db->fetchOne('SELECT id FROM sync_groups WHERE id=? AND user_id=? FOR UPDATE', [$id,$this->uid])) {
                throw new InvalidArgumentException('Groupe indisponible.');
            }
            $old = array_column($this->db->fetchAll('SELECT device_id FROM sync_members WHERE group_id=?', [$id]), 'device_id');
            if ($action === 'refresh') {
                $add = $old;
            } else {
                $ids = $form['devices'] ?? [];
                if (!is_array($ids) || !$ids) throw new InvalidArgumentException('Sélectionnez au moins un appareil.');
                $allowed = array_column(array_filter($this->devices(), fn($d) => $d['valid']), 'id');
                $selected = [];
                foreach ($ids as $raw) {
                    $device = filter_var($raw, FILTER_VALIDATE_INT);
                    if (!$device || !in_array($device, $allowed)) throw new InvalidArgumentException('Appareil indisponible.');
                    $selected[$device] = $device;
                }
                foreach (array_diff($old, $selected) as $device) {
                    $this->db->execute('DELETE FROM sync_members WHERE group_id=? AND device_id=?', [$id,$device]);
                }
                $add = array_diff($selected, $old);
                foreach ($add as $device) {
                    $this->db->execute('INSERT INTO sync_members(user_id,group_id,device_id) VALUES(?,?,?)', [$this->uid,$id,$device]);
                }
            }
            foreach ($add as $device) {
                $this->db->execute('INSERT INTO pending_sync(group_id,device_id,entry_id,revision)
                    SELECT group_id,?,id,revision FROM sync_entries WHERE group_id=?
                    ON DUPLICATE KEY UPDATE revision=VALUES(revision)', [$device,$id]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return null;
    }
}

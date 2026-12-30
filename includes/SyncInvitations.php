<?php
declare(strict_types=1);

final class SyncInvitations
{
    public function __construct(private Database $db, private int $uid) {}

    public function suggestions(string $prefix): array
    {
        $prefix=trim($prefix);
        if (!preg_match('/^[\pL\pN_. -]{2,40}$/uD',$prefix)) return [];
        $prefix=str_replace('_','!_',$prefix).'%';
        return array_column($this->db->fetchAll(
            "SELECT pseudo FROM users WHERE id<>? AND is_banned=0 AND pseudo LIKE ? ESCAPE '!' ORDER BY pseudo LIMIT 6",
            [$this->uid,$prefix]),'pseudo');
    }

    public function visible(): array
    {
        return $this->db->fetchAll("SELECT g.id,g.name,o.pseudo AS owner,u.pseudo AS guest,
            i.user_id AS guest_id,i.permission,i.status,g.user_id=? AS mine
            FROM sync_invitations i JOIN sync_groups g ON g.id=i.group_id
            JOIN users o ON o.id=g.user_id JOIN users u ON u.id=i.user_id
            WHERE g.user_id=? OR (i.user_id=? AND i.status<>'declined') ORDER BY g.name,u.pseudo",
            [$this->uid,$this->uid,$this->uid]);
    }

    public function change(array $form): void
    {
        $pdo=$this->db->getPdo();
        $pdo->beginTransaction();
        try {
            $this->apply($form);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function apply(array $form): void
    {
        $id=(int)($form['id']??0);
        $op=$form['operation']??'';
        $group=$this->db->fetchOne('SELECT user_id FROM sync_groups WHERE id=? AND file_name IS NULL FOR UPDATE',[$id]);
        if (!$group) throw new InvalidArgumentException('Dossier indisponible.');
        if ((int)$group['user_id']===$this->uid) {
            $guest=(int)($form['guest_id']??0);
            $permission=($form['permission']??'')==='write'?'write':'read';
            if ($op==='invite') {
                $target=trim((string)($form['target']??''));
                $user=$this->db->fetchOne(str_contains($target,'@')
                    ? 'SELECT id FROM users WHERE email=? AND email_verified_at IS NOT NULL'
                    : 'SELECT id FROM users WHERE pseudo=?',[$target]);
                if (!$user || (int)$user['id']===$this->uid) throw new InvalidArgumentException('Destinataire indisponible.');
                $this->db->execute("INSERT INTO sync_invitations(group_id,user_id,permission) VALUES(?,?,?)
                    ON DUPLICATE KEY UPDATE permission=IF(status='declined',VALUES(permission),permission),
                    status=IF(status='declined','pending',status)",[$id,$user['id'],$permission]);
                return;
            }
            if ($op==='rights') {
                $this->db->execute('UPDATE sync_invitations SET permission=? WHERE group_id=? AND user_id=?',[$permission,$id,$guest]);
                return;
            }
            if ($op==='revoke') {
                $this->db->execute('DELETE FROM sync_invitations WHERE group_id=? AND user_id=?',[$id,$guest]);
                return;
            }
        } else {
            if (in_array($op,['accept','decline'],true)) {
                $this->db->execute("UPDATE sync_invitations SET status=? WHERE group_id=? AND user_id=? AND status='pending'",
                    [$op==='accept'?'accepted':'declined',$id,$this->uid]);
                return;
            }
            if ($op==='attach') {
                $device=(int)($form['device']??0);
                $allowed=$this->db->fetchOne("SELECT d.id FROM sync_devices d JOIN users u ON u.id=d.user_id
                    JOIN sync_invitations i ON i.user_id=d.user_id WHERE d.id=? AND d.user_id=?
                    AND d.session_version=u.session_version AND i.group_id=? AND i.status='accepted'",[$device,$this->uid,$id]);
                if (!$allowed) throw new InvalidArgumentException('Accès refusé.');
                $this->db->execute('INSERT INTO sync_guests(group_id,user_id,device_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_error=NULL',[$id,$this->uid,$device]);
                $this->db->execute('INSERT INTO pending_guest(group_id,device_id,entry_id,revision)
                    SELECT group_id,?,id,revision FROM sync_entries WHERE group_id=? ON DUPLICATE KEY UPDATE revision=VALUES(revision)',[$device,$id]);
                return;
            }
        }
        throw new InvalidArgumentException('Action refusée.');
    }
}

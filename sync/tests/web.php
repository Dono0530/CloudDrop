<?php
/** CLI only, after importing schema.sql and the sync migration in an isolated *_test DB. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../../includes/SyncManager.php';

// Keep the production PHP configuration and sessions out of the test.
final class Database {
    private PDO $pdo;
    public function __construct() {
        $url = parse_url((string)getenv('DATABASE_URL'));
        if (!$url || $url['scheme'] !== 'mysql' || $url['host'] !== '127.0.0.1' ||
            !preg_match('~^/[a-zA-Z0-9_]+_test$~D', $url['path'])) {
            throw new RuntimeException('Use a disposable local *_test database.');
        }
        $this->pdo = new PDO('mysql:host=127.0.0.1;port='.($url['port'] ?? 3306).';dbname='.substr($url['path'],1).';charset=utf8mb4',
            rawurldecode($url['user']), rawurldecode($url['pass']), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
    }
    public function getPdo(): PDO {return $this->pdo;}
    private function query(string $sql, array $args): PDOStatement {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }
    public function fetchAll(string $sql, array $args): array {return $this->query($sql,$args)->fetchAll();}
    public function fetchOne(string $sql, array $args): ?array {return $this->query($sql,$args)->fetch() ?: null;}
    public function execute(string $sql, array $args): int {return $this->query($sql,$args)->rowCount();}
    public function insert(string $sql, array $args): string {
        $this->execute($sql,$args);
        return $this->pdo->lastInsertId();
    }
}

function check(bool $valid): void {
    if (!$valid) throw new RuntimeException('Check failed at line '.debug_backtrace()[0]['line']);
}
$db = new Database();
$ids = [];
try {
    for ($i=0; $i<2; $i++) {
        $ids[] = (int)$db->insert("INSERT INTO users(pseudo,mdp,password_auth_enabled) VALUES(?,'!',0)",
            ['sync_web_'.bin2hex(random_bytes(12))]);
    }
    $owner = new SyncManager($db,$ids[0],0);
    $other = new SyncManager($db,$ids[1],0);
    $token = $owner->change(['action'=>'device','name'=>'Bureau']);
    check(strlen($token)===68 && str_starts_with($token,'cds_'));
    $owner->change(['action'=>'device','name'=>'Portable']);
    $other->change(['action'=>'device','name'=>'Inconnu']);
    [$a,$b] = array_column($owner->devices(),'id');
    $stranger = $other->devices()[0]['id'];
    foreach ([['devices'=>[$stranger]],['devices'=>[$a],'file'=>'../clé'],['devices'=>[$a],'file'=>'a\b']] as $invalid) {
        try {
            $owner->change($invalid+['action'=>'group','name'=>'Refus']);
            check(false);
        } catch (InvalidArgumentException $expected) {}
    }
    check(!$owner->groups());
    $owner->change(['action'=>'group','name'=>'Cours','devices'=>[$a],'file'=>'été.txt']);
    $group = $owner->groups()[0]['id'];
    $db->execute("INSERT INTO sync_entries(group_id,path_hash,relative_path,revision,fingerprint,manifest,size_bytes,deleted)
        VALUES(?,REPEAT('a',64),'été.txt',1,REPEAT('b',64),'{}',0,0)",[$group]);
    $owner->change(['action'=>'members','id'=>$group,'devices'=>[$a,$b]]);
    check((int)$owner->groups()[0]['members'][$b]['pending']===1);
    $owner->change(['action'=>'refresh','id'=>$group]);
    check((int)$owner->groups()[0]['members'][$a]['pending']===1);
    $other->change(['action'=>'delete','id'=>$group]);
    $other->change(['action'=>'revoke','id'=>$a]);
    check(count($owner->groups()[0]['members'])===2);
    $owner->change(['action'=>'revoke','id'=>$b]);
    check(count($owner->groups()[0]['members'])===1);
    $owner->change(['action'=>'delete','id'=>$group]);
    check(!$owner->groups());
    require_once __DIR__.'/../../includes/SyncInvitations.php';
    $owner->change(['action'=>'group','name'=>'Équipe','devices'=>[$a]]);
    $id=$owner->groups()[0]['id'];
    $sender=new SyncInvitations($db,$ids[0]);
    $recipient=new SyncInvitations($db,$ids[1]);
    $target=$db->fetchOne('SELECT pseudo FROM users WHERE id=?',[$ids[1]])['pseudo'];
    check(in_array($target,$sender->suggestions($target),true));
    check($recipient->suggestions($target)===[]);
    check($sender->suggestions('%%')===[]);
    $invite=['operation' =>'invite','id'=>$id,'target'=>$target];
    $attach=['operation'=>'attach','id'=>$id,'device'=>$stranger];
    $sender->change($invite);
    $recipient->change(['operation'=>'decline','id'=>$id]);
    try { $recipient->change($attach); check(false); } catch (InvalidArgumentException $expected) {}
    $sender->change($invite);
    $recipient->change(['operation'=>'accept','id'=>$id]);
    $recipient->change($attach);
    check($sender->visible()[0]['status']==='accepted');
    $sender->change(['operation'=>'revoke','id'=>$id,'guest_id'=>$ids[1]]);
    check(!$recipient->visible());
    echo "Web sync OK\n";
} finally {
    foreach ($ids as $uid) $db->execute('DELETE FROM users WHERE id=?',[$uid]);
}

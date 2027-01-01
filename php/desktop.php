<?php
declare(strict_types=1);
// Separate from browser sessions. A desktop credential authorizes joining this
// account's groups. Ordinary per-group agent keys cannot call these actions.
$_COOKIE = [];
require_once __DIR__.'/../config/init.php';
session_write_close();
header_remove('Set-Cookie');
header('Content-Type: application/json');
header('Cache-Control: no-store');
function reply(array $result = [], int $status = 200): never {
    http_response_code($status);
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply([],405);
$upload=$_SERVER['HTTP_X_DESKTOP_TOKEN']??'';
$input = $upload!=='' ? ['op'=>isset($_SERVER['HTTP_X_DESKTOP_AVATAR'])?'avatar':'upload','secret'=>$upload] : json_decode(file_get_contents('php://input',false,null,0,12289),true,4);
if (!is_array($input)) reply([],400);
$op = $input['op'] ?? '';
$db = Database::getInstance();
$settings = SiteControl::settings();
$maintenance=$settings['maintenance_mode']==='1';
if ($maintenance && $op==='exchange') reply([],503);
$dir = rtrim(TEMP_DIR,'/').'/desktop-auth';
$verified="(u.email_verified_at IS NOT NULL OR EXISTS (SELECT 1 FROM oauth_accounts a WHERE a.user_id=u.id AND a.provider='google' AND a.email_verified=1 AND a.email<>''))";
if ($op==='exchange') {
    $code=$input['code']??'';
    $proof=$input['proof']??'';
    if (!is_string($code)||!is_string($proof)||!preg_match('/^[a-f0-9]{64}$/D',$code)) reply([],400);
    $file=$dir.'/'.hash('sha256',$code).'.grant';
    $f=@fopen($file,'r+');
    if (!$f || !flock($f,LOCK_EX)) reply([],401);
    $grant=json_decode(stream_get_contents($f),true);
    if (!$grant || $grant[3]<time() || !hash_equals($grant[2],hash('sha256',$proof))) reply([],401);
    if (!ftruncate($f,0)) reply([],503);
    fclose($f);
    @unlink($file);
    $user=$db->fetchOne("SELECT id FROM users u WHERE id=? AND session_version=? AND $verified",[$grant[0],$grant[1]]);
    if (!$user || SiteControl::isUserBanned((int)$grant[0])) reply([],403);
    $secret='win_'.bin2hex(random_bytes(32));
    $name=substr(preg_replace('/[^a-zA-Z0-9_-]/','',(string)($input['pc']??'PC')),0,48);
    $db->execute('INSERT INTO sync_devices(user_id,name,token_hash,session_version) VALUES(?,?,?,?)',
        [$grant[0],$name.' · '.bin2hex(random_bytes(3)),hash('sha256','cds_'.hash('sha256',$secret)),$grant[1]]);
    reply(['secret'=>$secret]);
}
if ($op === 'request' || $op==='nativeCode') {
    $email = AccountMail::normalize($input['email'] ?? '');
    if (!$email || !Mailer::enabled()) reply([],400);
    if (!AccountMail::allowDesktop($email)) reply([],429);
    $nonce = bin2hex(random_bytes(32));
    $user = $db->fetchOne('SELECT id,session_version FROM users WHERE email=? AND email_verified_at IS NOT NULL',[$email]);
    if ($user && !SiteControl::isUserBanned((int)$user['id'])) {
        if (!is_dir($dir) && !mkdir($dir,0700) && !is_dir($dir)) reply([],503);
        foreach (glob($dir.'/*.otp') as $old) if (filemtime($old)<time()-600) @unlink($old);
        $code = (string)random_int(10000000,99999999);
        $row = [$user['id'],$user['session_version'],$email,hash('sha256',$nonce.$code),time()+600,5,$op==='nativeCode'];
        if (!file_put_contents($dir.'/'.hash('sha256',$nonce).'.otp',json_encode($row),LOCK_EX)) reply([],503);
        try { Mailer::send($email,'Connexion à CloudDrop pour Windows',
            "Votre code à usage unique est $code. Il expire dans 10 minutes.\n\nCette connexion peut autoriser l’accès à votre compte, à vos fichiers et à vos synchronisations sur un PC. Ne communiquez ce code à personne. Ignorez ce message si vous n’avez pas demandé cette connexion."); } catch (Throwable $e) { error_log("CloudDrop desktop delivery unavailable"); }
    }
    reply(['nonce'=>$nonce]);
}
if ($op === 'verify' || $op==='nativeLogin') {
    $nonce=$input['nonce']??'';
    $code=$input['code']??'';
    if (!is_string($nonce)||!is_string($code)||!preg_match('/^[a-f0-9]{64}$/D',$nonce)) reply([],400);
    $file=$dir.'/'.hash('sha256',$nonce).'.otp';
    $f=@fopen($file,'r+');
    if (!$f || !flock($f,LOCK_EX)) reply([],401);
    $row=json_decode(stream_get_contents($f),true);
    if (!$row || ($row[6]??false)!==($op==='nativeLogin') || $row[4]<time() || $row[5]<=0) reply([],401);
    $valid=hash_equals($row[3],hash('sha256',$nonce.$code));
    rewind($f);
    if (!ftruncate($f,0)) reply([],503);
    if (!$valid) {
        $row[5]--;
        fwrite($f,json_encode($row));
        fclose($f);
        reply([],401);
    }
    // The locked file was truncated before validating this one-time code.
    fclose($f);
    @unlink($file);
    $user=$db->fetchOne('SELECT id FROM users WHERE id=? AND session_version=? AND email=? AND email_verified_at IS NOT NULL',array_slice($row,0,3));
    if (!$user || SiteControl::isUserBanned((int)$row[0])) reply([],403);
    if ($op==='nativeLogin') {
        require_once __DIR__.'/../includes/Auth.php';
        $auth=$db->fetchOne('SELECT password_auth_enabled,role FROM users WHERE id=?',[$row[0]]);
        if (!$auth || ($maintenance && !in_array($auth['role'],['admin','super_admin'],true))) reply([],503);
        if ((!empty($auth['password_auth_enabled']) || $auth['role']!=='user') &&
            !Auth::verifyAccountPassword((int)$row[0],(string)($input['password']??''))) reply(['error'=>'Connexion refusée. Demandez un nouveau code et vérifiez le mot de passe.'],422);
    } elseif ($maintenance) reply([],503);
    $secret=($op==='nativeLogin'?'win_':'').bin2hex(random_bytes(32));
    $name=preg_replace('/[^a-zA-Z0-9_-]/','',substr((string)($input['pc']??'PC'),0,48));
    $db->execute('INSERT INTO sync_devices(user_id,name,token_hash,session_version) VALUES(?,?,?,?)',
        [$row[0],$name.' · '.bin2hex(random_bytes(3)),hash('sha256','cds_'.hash('sha256',$secret)),$row[1]]);
    reply(['secret'=>$secret]);
}
$secret=$input['secret']??'';
if (!is_string($secret)||!preg_match('/^(?:win_)?[a-f0-9]{64}$/D',$secret)) reply([],401);
$d=$db->fetchOne('SELECT d.id,d.user_id,u.pseudo,u.role,u.ui_style,u.avatar_filename,d.session_version FROM sync_devices d JOIN users u ON u.id=d.user_id
    WHERE d.token_hash=? AND d.session_version=u.session_version AND '.$verified,
    [hash('sha256','cds_'.hash('sha256',$secret))]);
if (!$d) {
    $known=$db->fetchOne('SELECT d.id FROM sync_devices d JOIN users u ON d.user_id=u.id
        WHERE d.token_hash=? AND d.session_version=u.session_version',
        [hash('sha256','cds_'.hash('sha256',$secret))]);
    if ($known) reply(['error'=>'Vérification du compte requise.'],403);
    reply(['code'=>'device_revoked'],401);
}
if (SiteControl::isUserBanned((int)$d['user_id'])) reply([],403);
$uid=(int)$d['user_id'];
$device=(int)$d['id'];
$admin=str_starts_with($secret,'win_') && ($d['role']==='admin' || ($d['role']==='super_admin' && $uid===SUPER_ADMIN_ID));
if ($maintenance && $op!=='logout' && (!$admin || !in_array($op,['admin','adminChange','list','profilePhoto'],true))) reply(['error'=>$settings['maintenance_message']],503);
if (!$admin && (($settings['uploads_disabled']==='1' && in_array($op,['upload','progress','avatar'],true))
    || ($settings['downloads_disabled']==='1' && in_array($op,['download','preview'],true)))) reply([],503);
if ($op==='logout') {
    $db->execute('DELETE FROM sync_devices WHERE id=? AND user_id=?',[$device,$uid]);
    reply(['ok'=>true]);
}
if ($op==='profilePhoto' && str_starts_with($secret,'win_')) {
    require_once __DIR__.'/../includes/Avatar.php';
    $file=$d['avatar_filename'] ?? '';
    if (!Avatar::validFilename($file)) reply([],404);
    $path=Avatar::path($file);
    if (!$path || is_link($path) || !is_file($path)) reply([],404);
    header('Content-Type: application/octet-stream');
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}
$sharing=new SyncInvitations($db,$uid);
if ($op==='invitation' || $op==='attach') {
    if (!str_starts_with($secret,'win_')) reply([],403);
    $input['device']=$device;
    if ($op==='attach') $input['operation']='attach';
    try { $sharing->change($input); }
    catch (InvalidArgumentException $e) { reply(['error'=>$e->getMessage()],422); }
    reply(['id'=>(int)$input['id']]);
}
if ($op==='detach') {
    $id=(int)($input['id']??0);
    $db->execute('DELETE FROM sync_guests WHERE user_id=? AND device_id=? AND group_id=?',[$uid,$device,$id]);
    $db->execute('DELETE FROM sync_members WHERE user_id=? AND device_id=? AND group_id=?',[$uid,$device,$id]);
    reply(['id'=>$id]);
}
if ($op==='create' || $op==='join') {
    $pdo=$db->getPdo();
    $pdo->beginTransaction();
    if ($op==='create') {
        $name=trim((string)($input['name']??''));
        if(!preg_match('/^[^\p{C}]{1,80}$/uD',$name)) reply([],422);
        try {$id=(int)$db->insert('INSERT INTO sync_groups(user_id,name) VALUES(?,?)',[$uid,$name]);}
        catch(PDOException $e){$pdo->rollBack();reply([],409);}
    } else {
        $id=(int)($input['id']??0);
        if (!$db->fetchOne('SELECT id FROM sync_groups WHERE id=? AND user_id=? AND file_name IS NULL FOR UPDATE',[$id,$uid])) reply([],403);
    }
    $db->execute('INSERT INTO sync_members(user_id,group_id,device_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_error=NULL',[$uid,$id,$device]);
    $db->execute('INSERT INTO pending_sync(group_id,device_id,entry_id,revision) SELECT group_id,?,id,revision FROM sync_entries WHERE group_id=? ON DUPLICATE KEY UPDATE revision=VALUES(revision)',[$device,$id]);
    $pdo->commit();
    reply(['id'=>$id]);
}
if ($op!=='list') {
    if (!str_starts_with($secret,'win_')) reply([],403);
    require __DIR__.'/../includes/DesktopCloud.php';
}
$guests=$db->fetchAll("SELECT g.id,g.name,i.permission,1 AS guest,
    EXISTS(SELECT 1 FROM sync_guests m WHERE m.device_id=? AND m.group_id=g.id) AS linked,
    (SELECT COUNT(*) FROM sync_entries e WHERE e.group_id=g.id AND e.deleted=0) AS files,
    (SELECT COALESCE(SUM(e.size_bytes),0) FROM sync_entries e WHERE e.group_id=g.id AND e.deleted=0) AS bytes,
    (SELECT COUNT(*) FROM pending_guest p WHERE p.group_id=g.id AND p.device_id=?) AS pending
    FROM sync_invitations i JOIN sync_groups g ON g.id=i.group_id WHERE i.user_id=? AND i.status='accepted'",[$device,$device,$uid]);
$fm=new FileManager();
$members=$db->fetchAll("SELECT m.group_id,d.name,m.last_sync,m.last_error FROM sync_members m JOIN sync_devices d ON d.id=m.device_id WHERE m.user_id=? ORDER BY d.name",[$uid]);
reply(['admin'=>$admin,'photo'=>empty($d['avatar_filename'])?'':hash('sha256',$d['avatar_filename']),'members'=>$members,'used'=>$fm->getUserStats($uid)['total_size'],'quota'=>$fm->getUserStorageQuota($uid),'invitations'=>$sharing->visible(),'style'=>$d['ui_style'],'account'=>$d['pseudo'],'device'=>$device,'groups'=>array_merge($guests,$db->fetchAll(
    'SELECT g.id,g.name,EXISTS(SELECT 1 FROM sync_members m WHERE m.device_id=? AND m.group_id=g.id) AS linked,(SELECT COUNT(*) FROM sync_members m WHERE m.group_id=g.id) AS pcs,
    (SELECT COUNT(*) FROM sync_entries e WHERE e.group_id=g.id AND e.deleted=0) AS files,
    (SELECT COALESCE(SUM(e.size_bytes),0) FROM sync_entries e WHERE e.group_id=g.id AND e.deleted=0) AS bytes,
    (SELECT COUNT(*) FROM pending_sync p WHERE p.group_id=g.id AND p.device_id=?) AS pending
    FROM sync_groups g WHERE g.user_id=? AND g.file_name IS NULL ORDER BY g.name',[$device,$device,$uid]))]);

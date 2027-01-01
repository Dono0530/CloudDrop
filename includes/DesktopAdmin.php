<?php
declare(strict_types=1);
// Only the authenticated Windows endpoint supplies these values.
if (empty($admin) || !isset($uid,$d,$op,$db,$fm,$input)) { http_response_code(403); exit; }
$super=$d['role']==='super_admin' && $uid===SUPER_ADMIN_ID;
if ($op==='admin') {
    $stats=$fm->getGlobalStats();
    $accounts=$db->fetchAll("SELECT u.id,u.pseudo,u.role,u.storage_quota_bytes,u.created_at,
        (u.is_banned=1 AND (u.banned_until IS NULL OR u.banned_until>NOW())) AS banned,
        u.ban_reason,u.banned_until,COUNT(f.id) AS files,COALESCE(SUM(f.file_size),0) AS bytes,MAX(f.uploaded_at) AS latest
        FROM users u LEFT JOIN files f ON f.user_id=u.id AND f.deleted_at IS NULL
        GROUP BY u.id,u.pseudo,u.role,u.storage_quota_bytes,u.created_at,u.is_banned,u.banned_until,u.ban_reason ORDER BY u.pseudo");
    foreach ($accounts as &$account) {
        $account['protected']=(int)$account['id']===SUPER_ADMIN_ID || $account['role']==='super_admin' || (int)$account['id']===$uid;
    }
    unset($account);
    $activity=$fields($fm->getRecentActivity(30),'created_at pseudo action details ip_address');
    foreach ($activity as &$entry) $entry['ip_address']=clouddrop_display_ip((string)($entry['ip_address']??''));
    unset($entry);
    reply(['users'=>count($accounts),'accounts'=>$accounts,'files'=>(int)$stats['total_files'],
        'bytes'=>(int)$stats['total_size'],'super'=>$super,'controls'=>SiteControl::settings(),
        'quota'=>USER_STORAGE_QUOTA,'audit'=>!empty($input['audit'])?$fm->auditStorage():null,
        'activity'=>$activity]);
}
require_once __DIR__.'/Auth.php';
$kind=$input['kind']??'';
if (!in_array($kind,['role','deleteUser','quota','ban','unban','controls'],true)) reply([],400);
if (in_array($kind,['role','deleteUser'],true) && !$super) reply([],403);
if (!Auth::verifyAccountPassword($uid,$password)) reply(['error'=>'Mot de passe incorrect ou trop de tentatives.'],422);
$pdo=$db->getPdo();
$details="Compte #$id";
try {
    if ($kind!=='deleteUser') $pdo->beginTransaction();
    $actor=$db->fetchOne('SELECT role,session_version FROM users WHERE id=? FOR UPDATE',[$uid]);
    if (!$actor || $actor['role']!==$d['role'] || (int)$actor['session_version']!==(int)$d['session_version']) throw new Exception('Session expirée.');
    if ($kind!=='controls') {
        $target=$db->fetchOne('SELECT role,pseudo FROM users WHERE id=? FOR UPDATE',[$id]);
        if (!$target || $target['pseudo']!==($input['target']??null)) throw new Exception('Compte modifié. Actualisez la liste.');
        if ($kind!=='quota' && ($id===$uid || $id===SUPER_ADMIN_ID || $target['role']==='super_admin' || (!$super && $target['role']!=='user')))
            throw new Exception('Compte protégé.');
    }
    switch ($kind) {
        case 'quota':
            $raw=str_replace(',','.',$name);
            if ($raw!=='' && (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$raw) || (float)$raw<0.1 || (float)$raw>1000000))
                throw new Exception('Quota invalide. Saisissez de 0,1 à 1 000 000 Go.');
            $db->execute('UPDATE users SET storage_quota_bytes=? WHERE id=?',[$raw===''?null:(int)round((float)$raw*1073741824),$id]);
            $details.=' • quota '.($raw===''?'global':$raw.' Go');
            break;
        case 'controls':
            $controls=$input['controls']??[];
            foreach (['maintenance_mode','uploads_disabled','downloads_disabled','block_elevated_share_links'] as $key)
                if (!in_array($controls[$key]??null,['0','1'],true)) throw new Exception('Réglages incomplets.');
            if (!is_string($controls['maintenance_message']??null) || strlen($controls['maintenance_message'])>300)
                throw new Exception('Message limité à 300 octets.');
            (new SiteControl())->saveSettings($controls);
            $details='Disponibilité modifiée';
            break;
        case 'role':
            if (!in_array($name,['admin','user'],true)) throw new Exception('Rôle invalide.');
            $db->execute('UPDATE users SET role=?,session_version=session_version+1 WHERE id=?',[$name,$id]);
            $details.=' • rôle '.$name;
            break;
        case 'ban':
            $duration=$input['duration']??null;
            if (!in_array($duration,[3600,86400,604800,2592000,0],true)) throw new Exception('Durée invalide.');
            $until=$duration?gmdate('Y-m-d H:i:s',time()+$duration):null;
            $db->execute('UPDATE users SET is_banned=1,banned_until=?,ban_reason=?,session_version=session_version+1 WHERE id=?',[$until,mb_substr($name,0,255),$id]);
            $details.=' • '.($until??'permanent').' • '.mb_substr($name,0,100);
            break;
        case 'unban':
            $db->execute('UPDATE users SET is_banned=0,banned_until=NULL,ban_reason=NULL WHERE id=?',[$id]);
            break;
        case 'deleteUser':
            if ($name!==$target['pseudo']) throw new Exception('Retapez le pseudo pour confirmer.');
            AccountDeletion::delete($id);
            break;
    }
    $db->execute('INSERT INTO activity_log(user_id,action,details,ip_address,created_at) VALUES(?,?,?,?,NOW())',
        [$uid,'admin_'.$kind,$details,clouddrop_client_ip()]);
    if ($pdo->inTransaction()) $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
reply(['ok'=>true]);

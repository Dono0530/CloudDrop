<?php
declare(strict_types=1);
// Only reached after a verified desktop grant in desktop.php.
if (!isset($uid,$device,$op,$input)) { http_response_code(404); exit; }
$fm=new FileManager();
$id=(int)($input['id']??0);
$folder=(int)($input['folder']??0);
$name=trim((string)($input['name']??''));
$perm=($input['write']??false) ? 'write':'read';
$limit=(int)($input['limit']??0) ?: null;
$password=(string)($input['password']??'');
$hours=(int)($input['hours']??24);
$fields=static fn(array $rows,string $names)=>array_map(static fn($r)=>array_intersect_key($r,array_flip(explode(' ',$names))),$rows);
try {
    switch ($op) {
    case 'syncFiles':
        $offset=max(0,(int)($input['offset']??0));
        if (strlen($name)>512) reply([],422);
        // Check the grant in the same statement that reads file names.
        $rows=$db->fetchAll("SELECT e.relative_path AS path,e.size_bytes AS bytes,e.updated_at
            FROM sync_entries e JOIN sync_groups g ON g.id=e.group_id
            WHERE e.group_id=? AND e.deleted=0 AND
              (g.user_id=? OR EXISTS (SELECT 1 FROM sync_invitations i WHERE i.group_id=g.id
                 AND i.user_id=? AND i.status='accepted'))
              AND LOCATE(LOWER(?),LOWER(e.relative_path))>0
            ORDER BY e.relative_path,e.id LIMIT 51 OFFSET $offset",[$id,$uid,$uid,$name]);
        foreach ($rows as $index=>$row) $rows[$index]['date']=Ui::formatDate($row['updated_at']);
        reply(['files'=>array_slice($rows,0,50),'more'=>count($rows)>50,'offset'=>$offset,'group'=>$id]);
    case 'avatar':
    case 'removeAvatar':
        $old=$db->fetchOne('SELECT avatar_filename FROM users WHERE id=?',[$uid])['avatar_filename']??null;
        $filename=null;
        if ($op==='avatar') {
            if ($upload==='') reply([],400);
            $bytes=file_get_contents('php://input',false,null,0,Avatar::MAX_BYTES+1);
            if (!$bytes || strlen($bytes)>Avatar::MAX_BYTES) reply([],413);
            $image=@getimagesizefromstring($bytes);
            $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $rule=Avatar::allowedMimes()[$mime]??null;
            if (!$rule || !$image || $image[2]!==$rule['image_type'] || min($image[0],$image[1])<1 ||
                max($image[0],$image[1])>Avatar::MAX_DIMENSION || $image[0]*$image[1]>Avatar::MAX_PIXELS) reply([],422);
            $filename=Avatar::newFilename($mime);
            if (!$filename) reply([],422);
            $path=Avatar::ensureDirectory().DIRECTORY_SEPARATOR.$filename;
            if (file_put_contents($path,$bytes,LOCK_EX)!==strlen($bytes)) {Avatar::delete($filename);reply([],503);}
            chmod($path,0600);
        }
        try {$db->execute('UPDATE users SET avatar_filename=? WHERE id=?',[$filename,$uid]);}
        catch(Throwable $e){if ($filename) Avatar::delete($filename);throw $e;}
        if (Avatar::validFilename($old)) Avatar::delete($old);
        break;
    case 'leaveGroup':
        $db->execute("DELETE FROM sync_invitations WHERE user_id=? AND group_id=? AND status='accepted'",[$uid,$id]);
        break;
    case 'refreshGroup':
    case 'deleteGroup':
        (new SyncManager($db,$uid,(int)$d['session_version']))->change(['action'=>$op==='refreshGroup'?'refresh':'delete','id'=>$id]);
        break;
    case 'rtc':
        if (!is_array($input['signal']??null)) reply([],400);
        $result=(new PeerRooms(rtrim(TEMP_DIR,'/').'/p2p'))->request($input['signal'],$uid,time());
        reply($result,$result['error']??200);
    case 'admin':
    case 'adminChange':
        if (!$admin) reply([],403);
        require __DIR__.'/DesktopAdmin.php';
        break;
    case 'confirmEmail':
        $token=trim((string)($input['token']??''));
        if (!$db->fetchOne("SELECT user_id FROM email_tokens WHERE user_id=? AND purpose='verify' AND token_hash=?",[$uid,hash('sha256',$token)])
            || !AccountMail::consume($token,'verify')) reply(['error'=>'Lien expiré ou incorrect.'],422);
        reply(['ok'=>true]);
    case 'unlinkGoogle':
    case 'deleteAccount':
        require_once __DIR__.'/Auth.php';
        if (!Auth::verifyAccountPassword($uid,$password)) reply(['error'=>'Mot de passe incorrect ou trop de tentatives.'],422);
        if ($op==='unlinkGoogle') {
            GoogleOAuth::unlinkAccount($uid);
            AccountMail::notify($uid,'Compte Google dissocié','Votre compte Google a été dissocié de CloudDrop.');
        } else {
            if ($uid===SUPER_ADMIN_ID || $d['role']==='super_admin' || !hash_equals(AccountDeletion::CONFIRMATION_PHRASE,$name)) reply([],403);
            AccountDeletion::delete($uid);
        }
        reply(['ok'=>true]);
    case 'changePassword':
    case 'changeEmail':
        require_once __DIR__.'/Auth.php';
        if (!Auth::verifyAccountPassword($uid,$password)) reply(['error'=>'Mot de passe incorrect ou trop de tentatives.'],422);
        $version=(int)$d['session_version'];
        if ($op==='changeEmail') {
            $email=AccountMail::normalize($name);
            if ($email && $db->fetchOne('SELECT id FROM users WHERE id=? AND email=? AND email_verified_at IS NOT NULL',[$uid,$email]))
                reply(['error'=>'Cette adresse est déjà vérifiée.'],422);
            if (!$email || !Mailer::enabled()) reply(['error'=>'Adresse invalide ou envoi de courriel indisponible.'],422);
            if (!AccountMail::requestVerification($uid,$email,$version)) reply(['error'=>'Envoi impossible. Réessayez plus tard.'],422);
            reply(['ok'=>true]);
        }
        $next=$input['next']??null;
        if (!is_string($next) || mb_strlen($next)<12 || strlen($next)>72 || str_contains($next,chr(0))) reply(['error'=>'12 caractères minimum et 72 octets maximum.'],422);
        $hash=password_hash($next,PASSWORD_DEFAULT,['cost'=>BCRYPT_COST]);
        if ($db->execute('UPDATE users SET mdp=?, session_version=session_version+1 WHERE id=? AND session_version=?',[$hash,$uid,$version])!==1) reply([],403);
        try {
            $db->execute("INSERT INTO activity_log(user_id,action,details,ip_address,created_at) VALUES(?,'password','Mot de passe modifié',?,NOW())",[$uid,clouddrop_client_ip()]);
        } catch (Throwable $e) { error_log('CloudDrop desktop password audit unavailable'); }
        AccountMail::notify($uid,'Mot de passe modifié','Votre mot de passe CloudDrop a été modifié. Si vous n’êtes pas à l’origine de cette action, contactez le support.');
        reply(['ok'=>true]);
    case 'pseudo':
        if ($d['role']==='super_admin') reply([],403);
        if (!preg_match('/^[a-zA-Z0-9_-]{3,30}$/D',$name) || !strcasecmp($name,'Dono0530') || $uid===SUPER_ADMIN_ID) reply([],422);
        $db->execute("UPDATE users SET pseudo=? WHERE id=? AND role<>'super_admin'",[$name,$uid]);
        reply(['pseudo'=>$name]);
    case 'appearance':
        if (!in_array($name,['liquid','graphite','minimal'],true)) reply([],422);
        $db->execute('UPDATE users SET ui_style=? WHERE id=?',[$name,$uid]); break;
    case 'newKey':
        $days=(int)($input['days']??0);
        $scope=$input['scope']??'';
        if ($name===''||mb_strlen($name)>60||!in_array($days,[7,30,90,365],true)||!in_array($scope,['upload','download','both'],true)) reply([],422);
        $key='cd_'.bin2hex(random_bytes(32));
        $db->execute("INSERT INTO api_keys(user_id,session_version,label,digest,scope,expires_at) SELECT user_id,session_version,?,?,?,NOW()+INTERVAL $days DAY FROM sync_devices WHERE id=? AND user_id=?",[$name,hash('sha256',$key),$scope,$device,$uid]);
        reply(['key'=>$key]);
    case 'suggest': reply(['names'=>$sharing->suggestions($name)]);
    case 'cloud':
        $filters=['visible_to_user_id'=>$uid,'folder_id'=>$folder,'search'=>$name,'limit'=>101,'offset'=>max(0,(int)($input['offset']??0))];
        $filters['sort']=['date_desc','date_asc','size_asc','size_desc'][(int)($input['sort']??0)]??'date_desc';
        $filters['kind']=(int)($input['kind']??0);
        if (!empty($input['recent']) || ($name!=='' && !isset($input['kind']))) unset($filters['folder_id']);
        $files=$fields($fm->getFiles($filters),'id original_name file_size sha256 uploader_name risk_level uploaded_at');
        foreach ($files as $index=>$file) $files[$index]['local_date']=Ui::formatDate($file['uploaded_at']);
        $extra=[];
        if (!empty($input['home'])) {
            $global=$fm->getGlobalStats();
            $extra['global']=['files'=>(int)$global['total_files'],'users'=>(int)$global['total_users'],'size'=>FileManager::formatBytes($global['total_size'])];
        }
        if (!empty($input['recent'])) {
            $extra['activity']=$fields(array_slice($fm->getRecentActivityForUser($uid),0,4),'created_at action');
        }
        reply($extra+['files'=>$files,
            'folders'=>$fields($fm->getChildFolders($folder,$uid),'id name'),
            'targets'=>$fields($fm->getFoldersForUpload($uid),'id name'),
            'chunk'=>CHUNK_SIZE,'stats'=>$fm->getUserStats($uid),'quota'=>$fm->getUserStorageQuota($uid)]);
    case 'shares':
        $links=[];
        foreach ($fm->getUserShares($uid) as $share) {
            $deleted=!empty($share['file_deleted_at']) || empty($share['original_name']);
            $end=Ui::timestamp($share['expires_at']) ?? 0;
            $limited=$share['download_limit']!==null && (int)$share['download_count']>=(int)$share['download_limit'];
            $share['status']=$deleted?'deleted':($end<=time()?'expired':($limited?'limited':'active'));
            $share['local_date']=Ui::formatDate($share['expires_at']);
            $share['end']=$end;
            if ($deleted) $share['original_name']='Fichier supprimé';
            $links[]=$share;
        }
        reply(['links'=>$fields($links,'id original_name token expires_at end local_date status download_count download_limit password_protected'),
            'shared'=>$fields($fm->getFolderSharesForUser($uid),'id folder_name owner_name recipient_name permission')]);
    case 'account':
        reply(['google'=>(bool)$db->fetchOne("SELECT user_id FROM oauth_accounts WHERE user_id=? AND provider='google'",[$uid]),
            'protected'=>$uid===SUPER_ADMIN_ID || $d['role']==='super_admin','groups'=>(new SyncManager($db,$uid,(int)$d['session_version']))->groups(),'photo'=>empty($d['avatar_filename'])?'':hash('sha256',$d['avatar_filename']),'profile'=>$db->fetchOne('SELECT ui_style,created_at,email,password_auth_enabled FROM users WHERE id=?',[$uid]),'devices'=>$db->fetchAll('SELECT id,name,last_seen FROM sync_devices WHERE user_id=?',[$uid]),
            'keys'=>$db->fetchAll('SELECT id,label,scope,expires_at FROM api_keys WHERE user_id=? AND session_version=(SELECT session_version FROM users WHERE id=?) AND expires_at>NOW()',[$uid,$uid]),
            'activity'=>$fields($fm->getRecentActivityForUser($uid),'created_at pseudo action details')]);
    case 'upload':
    case 'progress':
        $transfer=$input['transfer']??$_SERVER['HTTP_X_TRANSFER_ID']??'';
        if (!is_string($transfer)||!preg_match('/^[a-f0-9]{64}$/D',$transfer)) reply([],400);
        define('API_UPLOAD_USER',$uid);
        $apiTransfer=hash('sha256',"desktop:$device:$transfer");
        if ($op==='progress') {require __DIR__.'/../php/upload_progress.php';exit;}
        if ($upload==='') reply([],400);
        $_SERVER['HTTP_X_FILE_ID']=$apiTransfer;
        require __DIR__.'/../php/upload_chunk.php';
        exit;
    case 'download':
        $file=$fm->getFileById($id);
        if (!$file || !$fm->canAccessFile($file,$uid)) reply([],404);
        if (($file['risk_level']??'')==='elevated' && ($input['confirmed']??false)!==true) reply([],403);
        $path=FileStream::resolvePath($file);
        $range=HttpByteRange::fromRequest(FileStream::plainSize($file,$path));
        FileDownloadHeaders::send($file['original_name']);
        FileStream::send($file,$path,$range);
        exit;
    case 'folder': $fm->createFolder($name,$uid,$folder); break;
    case 'rename': $fm->renameFile($id,$name,$uid); break;
    case 'move': $fm->moveFile($id,$folder,$uid); break;
    case 'delete': $fm->deleteFile($id,$uid); break;
    case 'deleteFolder': $fm->deleteFolder($id,$uid); break;
    case 'shareFolder': $fm->createFolderShare($id,$uid,$name,$perm); break;
    case 'permission': $fm->updateFolderShare($id,$uid,$perm); break;
    case 'unshare': $fm->deleteFolderShare($id,$uid); break;
    case 'leave': $fm->leaveFolderShare($id,$uid); break;
    case 'share': $link=$fm->createShare($id,$uid,$hours,false,$password,$limit); reply(['token'=>$link['token']]);
    case 'expiry': $fm->updateShareExpiry($id,$uid,$hours); break;
    case 'settings': $fm->updateShareSettings($id,$uid,$password,($input['remove']??false)===true,$limit); break;
    case 'logs': reply(['logs'=>$fm->getShareAccessLogs($id,$uid)]);
    case 'revoke': $fm->deleteShare($id,$uid); break;
    case 'forget': if ($id===$device) reply([],400);
        $db->execute('DELETE FROM sync_devices WHERE id=? AND user_id=?',[$id,$uid]); break;
    case 'revokeKey': $db->execute('DELETE FROM api_keys WHERE id=? AND user_id=?',[$id,$uid]); break;
    default: reply([],400);
    }
    reply(['ok'=>true]);
} catch (Throwable $e) {
    reply(['error'=>get_class($e)===Exception::class ? $e->getMessage() : 'Opération impossible. Vérifiez vos droits.'],422);
}

<?php
declare(strict_types=1);
// Isolated fixture. Copy beside CryptoManager.php and UploadStorage.php outside
// the web root and bind the PHP CLI server exclusively to loopback.
if (PHP_SAPI === 'cli-server') {
    if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1' || $_SERVER['REQUEST_METHOD'] !== 'POST'
        || !is_file('secret') || !hash_equals(file_get_contents('secret'), $_SERVER['HTTP_X_BENCH'] ?? '')) {
        http_response_code(403); exit;
    }
    require 'CryptoManager.php';
    require 'UploadStorage.php';
    $mode = $_GET['mode'];
    $id = (int)$_GET['id'];
    $n = (int)$_GET['count'];
    $size = (int)$_SERVER['CONTENT_LENGTH'];
    if ($id < 0 || $id >= $n || $n > 256 || $size < 1 || $size > 12*1048576) { http_response_code(400); exit; }
    session_save_path(getcwd());
    session_id('test'.((int)$_GET['account']));
    session_start();
    if ($mode === 'v2') session_write_close();
    $prefix = 'run-'.(int)$_GET['account'].'-';
    $out = fopen($prefix.$id,'xb');
    $hash = CryptoManager::encryptTemporaryChunkStream(fopen('php://input','rb'),$out,
        random_bytes(32),'bench',$id,$size);
    if (!fsync($out)) throw new RuntimeException('sync');
    fclose($out);
    file_put_contents($prefix.$id.'.sha256',$hash);
    $lock=UploadStorage::lock($prefix.'lock');
    $meta=UploadStorage::readJson($prefix.'meta') ?? [];
    if ($mode==='v2') {
        $complete=UploadStorage::advanceCursor($meta,$prefix,$n);
    } else {
        for ($i=0;$i<$n;$i++) if (!UploadStorage::chunkDigest($prefix.$i)) break;
        $complete=$i===$n;
    }
    $meta['complete']=$complete;
    UploadStorage::writeJson($prefix.'meta',$meta);
    fclose($lock);
    echo $hash;
    exit;
}
if (PHP_SAPI !== 'cli' || !is_file('secret') || !is_file('UploadStorage.php')) exit(2);
[$script,$port,$mode,$mb,$chunk,$parallel,$accounts]=$argv;
$piece=(int)$chunk*1048576;
$n=(int)ceil($mb/$chunk);
$payload=random_bytes($piece);
$expected=hash('sha256',$payload);
$tail=substr($payload,0,$mb*1048576-($n-1)*$piece);
$tailHash=hash('sha256',$tail);
$mh=curl_multi_init();
$headers=['X-Bench: '.file_get_contents('secret'),'Content-Type: application/octet-stream','Expect:'];
$times=[];
$start=hrtime(true);
for ($i=0;$i<$n;$i++) for ($a=1;$a<=$accounts;$a++) {
    $h=curl_init("http://127.0.0.1:$port/?mode=$mode&count=$n&id=$i&account=$a");
    curl_setopt_array($h,[CURLOPT_HTTPHEADER=>$headers,CURLOPT_POSTFIELDS=>$i===$n-1?$tail:$payload,
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60,CURLOPT_PRIVATE=>(string)$i]);
    curl_multi_add_handle($mh,$h);
    if (($i+1)%$parallel===0 || $i===$n-1) {
        if ($a!=$accounts) continue;
        do {
            curl_multi_exec($mh,$active);
            if ($active) curl_multi_select($mh,.2);
        } while($active);
        while($info=curl_multi_info_read($mh)){
            $ch=$info['handle'];
            $last=(int)curl_getinfo($ch,CURLINFO_PRIVATE)===$n-1;
            if (curl_multi_getcontent($ch)!==($last?$tailHash:$expected)) throw new RuntimeException('HTTP '.curl_getinfo($ch,CURLINFO_RESPONSE_CODE));
            $times[]=curl_getinfo($ch,CURLINFO_TOTAL_TIME)*1000;
            curl_multi_remove_handle($mh,$ch);
        }
    }
}
$seconds=(hrtime(true)-$start)/1e9;
sort($times);
if(count($times)!==$n*(int)$accounts) throw new RuntimeException('count');
for($a=1;$a<=$accounts;$a++){
    if(!json_decode(file_get_contents("run-$a-meta"),true)['complete']) throw new RuntimeException('missing');
    for ($i=0;$i<$n;$i++) {
        unlink("run-$a-$i");
        unlink("run-$a-$i.sha256");
    }
    unlink("run-$a-meta");
    unlink("run-$a-lock");
}
printf("%s,%d,%d,%d,%d,%.3f,%.2f,%.2f\n",$mode,$mb,$chunk,$parallel,$accounts,$seconds,$mb*$accounts/$seconds,$times[(int)ceil(.95*count($times))-1]);

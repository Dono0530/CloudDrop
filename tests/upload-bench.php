<?php
declare(strict_types=1);
// CLI only. Run from a disposable directory outside the web root.
if (PHP_SAPI !== 'cli') exit;
foreach (['CryptoManager','UploadStorage'] as $name) require (is_file(__DIR__."/$name.php") ? __DIR__ : dirname(__DIR__).'/includes')."/$name.php";
[$script,$mode,$size,$part] = $argv;
if (!in_array($mode,['v1','v2','go'],true) || !in_array((int)$part,[4,8,12],true)) exit(2);
function runWorker($input,$out,$key,$i,$length): string {
    $worker=proc_open([__DIR__.'/benchgo'],[0=>['pipe','r'],1=>$out,2=>['pipe','w']],$pipes,null,[]);
    if (!is_resource($worker)) throw new RuntimeException('worker');
    $header=$key.pack('NJn',$i,$length,5).'bench';
    try {
        if (fwrite($pipes[0],$header)!==strlen($header) || stream_copy_to_stream($input,$pipes[0])!==$length)
            throw new RuntimeException('short write');
    } finally {
        fclose($pipes[0]);
        $result=stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $status=proc_close($worker);
    }
    if ($status!==0 || !preg_match('/^[a-f0-9]{64}$/D',$result)) throw new RuntimeException('worker failed');
    return $result;
}
$bytes = (int)$size * 1048576;
$block = (int)$part * 1048576;
$count = (int)ceil($bytes/$block);
if ($bytes <= 0 || disk_free_space('.') < $bytes*2+1073741824) exit(3);
$dir = getcwd().'/cdbench-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('benchmark directory');
$prefix = $dir.'/chunk-';
$key = random_bytes(32);
$meta = ['cursor'=>0];
$times = [];
$checks = 0;
$input = fopen('php://memory','w+b');
if (getenv("BENCH_STDIN")) { echo "ready"; flush(); } else fwrite($input,random_bytes($block));
$start = hrtime(true);
try {
    for ($i=0;$i<$count;$i++) {
        $t = hrtime(true);
        $length = min($block,$bytes-$i*$block);
        if (getenv("BENCH_STDIN")) {
            rewind($input);
            if (stream_copy_to_stream(STDIN,$input,$length)!==$length) throw new RuntimeException("truncated");
        }
        if ($length !== $block) ftruncate($input,$length);
        rewind($input);
        $out = fopen($prefix.$i,'xb');
        $hash = $mode==='go' ? runWorker($input,$out,$key,$i,$length)
            : CryptoManager::encryptTemporaryChunkStream($input,$out,$key,'bench',$i,$length);
        if (!fsync($out)) throw new RuntimeException('sync');
        fclose($out);
        file_put_contents($prefix.$i.'.sha256',$hash);
        if (getenv('BENCH_SYNC_DIGEST')==='1') {
            $d=fopen($prefix.$i.'.sha256','ab');
            if (!fsync($d)) throw new RuntimeException('digest');
            fclose($d);
        }
        if ($mode==='v1') {
            for ($n=0;$n<$count;$n++) {
                $checks++;
                $path=$prefix.$n;
                $digest=$path.'.sha256';
                $value=is_file($digest)&&!is_link($digest)?trim(file_get_contents($digest,false,null,0,65)):'';
                if (!is_file($path)||is_link($path)||!preg_match('/^[a-f0-9]{64}$/D',$value)) break;
            }
            $complete=$n===$count;
        } else {
            $complete=UploadStorage::advanceCursor($meta,$prefix,$count,$checks);
        }
        if ($complete !== ($i===$count-1)) throw new RuntimeException('completion');
        UploadStorage::writeJson($dir.'/meta',$meta);
        $times[]=(hrtime(true)-$t)/1e6;
    }
    $seconds=(hrtime(true)-$start)/1e9;
    sort($times);
    if ($mode==='go') {
        $last=fopen($prefix.($count-1),'rb');
        $plain=fopen('php://memory','w+b');
        $verified=CryptoManager::decryptTemporaryChunkStream($last,$plain,$key,'bench',$count-1,$length);
        rewind($plain);
        rewind($input);
        if ($verified!==$hash || stream_get_contents($plain)!==stream_get_contents($input)) throw new RuntimeException('roundtrip');
        fclose($last);
    }
    printf("%s,%d,%d,%.3f,%.2f,%.2f,%d,%d\n",$mode,$size,$part,$seconds,$size/$seconds,$times[(int)ceil(.95*$count)-1],$checks,memory_get_peak_usage(true));
} finally {
    foreach(new DirectoryIterator($dir) as $entry) if (!$entry->isDot()) unlink($entry->getPathname());
    rmdir($dir);
}

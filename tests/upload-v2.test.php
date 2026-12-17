<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../includes/UploadStorage.php';
require __DIR__.'/../includes/CryptoManager.php';

function expectUpload(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
$dir = sys_get_temp_dir().'/cd-v2-'.bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) throw new RuntimeException('mkdir');
$prefix = $dir.'/part-';
$put = static function(int $i) use ($prefix): void {
    file_put_contents($prefix.$i, 'encrypted fixture');
    file_put_contents($prefix.$i.'.sha256', hash('sha256', (string)$i));
};
try {
    define('TEMP_DIR', $dir);
    define('UPLOAD_LOCK_DIR', $dir);
    define('UPLOAD_CONCURRENT_LIMIT', 2);
    define('UPLOAD_RESUME_TTL', 86400);
    $first = UploadStorage::paths(1, str_repeat('a', 32))['meta'];
    $second = UploadStorage::paths(1, str_repeat('b', 32))['meta'];
    $third = UploadStorage::paths(1, str_repeat('c', 32))['meta'];
    $now = time();
    foreach ([$first, $second] as $path) {
        UploadStorage::writeJson($path, ['state' => 'receiving', 'updated_at' => $now]);
    }
    expectUpload(!UploadStorage::hasFreeTransferSlot(1, $third, $now), 'two live uploads');
    expectUpload(UploadStorage::hasFreeTransferSlot(1, $first, $now), 'exclude self');
    expectUpload(UploadStorage::hasFreeTransferSlot(1, $third, $now + 121), 'idle uploads release slots');
    expectUpload(is_file($first) && is_file($second), 'resume metadata retained');
    UploadStorage::writeJson($second, ['state' => 'encrypting', 'updated_at' => $now]);
    UploadStorage::writeJson($third, ['state' => 'receiving', 'updated_at' => $now + 121]);
    expectUpload(!UploadStorage::hasFreeTransferSlot(1, $first, $now + 121), 'resume respects active limit');

    $meta = [];
    foreach ([2, 0, 0, 3] as $i) {
        $put($i);
        expectUpload(!UploadStorage::advanceCursor($meta,$prefix,4), 'hole or duplicate');
        UploadStorage::writeJson($dir.'/meta', $meta);
        $meta = UploadStorage::readJson($dir.'/meta');
    }
    expectUpload($meta['cursor'] === 1, 'restart');
    unlink($prefix.'0');
    $put(1);
    expectUpload(!UploadStorage::advanceCursor($meta,$prefix,4) && $meta['cursor'] === 0, 'missing prefix');
    $put(0);
    file_put_contents($prefix.'3.sha256', 'bad');
    expectUpload(!UploadStorage::advanceCursor($meta,$prefix,4), 'invalid digest');
    $put(3);
    expectUpload(UploadStorage::advanceCursor($meta,$prefix,4), 'reconciliation');
    $meta = [];
    $checks = 0;
    $count = in_array('--large', $argv, true) ? 12800 : 128;
    for ($i=0; $i<$count; $i++) {
        if ($i>=4) $put($i);
        expectUpload(UploadStorage::advanceCursor($meta,$prefix,$count,$checks) === ($i===$count-1), 'completion');
    }
    expectUpload($checks <= 3*$count, 'linear index');
    echo "$count chunks, $checks checks\n";

    $key = random_bytes(32);
    $source = random_bytes(65537);
    $input = fopen('php://memory','w+b');
    $encrypted = fopen('php://memory','w+b');
    $output = fopen('php://memory','w+b');
    fwrite($input,$source);
    rewind($input);
    $hash = CryptoManager::encryptTemporaryChunkStream($input,$encrypted,$key,'test',1,strlen($source));
    rewind($encrypted);
    $actual = CryptoManager::decryptTemporaryChunkStream($encrypted,$output,$key,'test',1,strlen($source));
    rewind($output);
    expectUpload($actual === $hash && $hash === hash('sha256',$source) && stream_get_contents($output)===$source, 'round trip');
    fseek($encrypted,32);
    $byte = ord(fread($encrypted,1));
    fseek($encrypted,32);
    fwrite($encrypted,chr($byte ^ 1));
    rewind($encrypted);
    $rejected = false;
    try { CryptoManager::decryptTemporaryChunkStream($encrypted,$output,$key,'test',1,strlen($source)); }
    catch (RuntimeException) { $rejected = true; }
    expectUpload($rejected, 'corruption');
    echo "Upload V2 OK\n";
} finally {
    foreach (new DirectoryIterator($dir) as $entry) if (!$entry->isDot()) unlink($entry->getPathname());
    rmdir($dir);
}

<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../includes/FileScan.php';
function verifyScan(bool $ok): void {
    if (!$ok) throw new RuntimeException('Scan policy test failed');
}
foreach (['pending','infected','error','unknown',null] as $status) {
    $file = ['user_id'=>4,'scan_status'=>$status,'risk_level'=>'normal'];
    verifyScan(!FileScan::readable($file,4,true) && !FileScan::readable($file,4,false));
    verifyScan(!FileScan::clean($file) && !FileScan::ownerOnly($file,4) && !FileScan::shareable($file));
}
$limited = ['user_id'=>4,'scan_status'=>'limited'];
verifyScan(!FileScan::readable($limited,4,false) && !FileScan::readable($limited,3,true) && FileScan::readable($limited,4,true));
verifyScan(FileScan::ownerOnly($limited,4) && !FileScan::ownerOnly($limited,3) && !FileScan::shareable($limited));
verifyScan(FileScan::shareable(['scan_status'=>'clean','risk_level'=>'normal']));
verifyScan(FileScan::inspect([], FileScan::MAX_BYTES + 1) === 'limited');
verifyScan(FileScan::verdict('stream: OK') === 'clean');
verifyScan(FileScan::verdict('stream: Eicar-Test-Signature FOUND') === 'infected');
verifyScan(FileScan::verdict('stream: Heuristics.Limits.Exceeded.MaxFileSize FOUND') === 'limited');
foreach (['','stream: ERROR','stream: OK extra','INSTREAM size limit exceeded. ERROR'] as $reply) {
    try { FileScan::verdict($reply); throw new LogicException('Invalid scan accepted'); }
    catch (RuntimeException) {}
}
$dir = sys_get_temp_dir() . '/cd-scan-' . bin2hex(random_bytes(10));
if (!mkdir($dir, 0700)) throw new RuntimeException('fixture');
define('TEMP_DIR', $dir);
try {
    verifyScan(!FileScan::uploading());
    touch($dir . '/transfer.meta');
    verifyScan(FileScan::uploading());
    touch($dir . '/transfer.meta', time() - 10);
    verifyScan(!FileScan::uploading());
} finally {
    unlink($dir . '/transfer.meta');
    rmdir($dir);
}
echo "Antivirus policy OK\n";

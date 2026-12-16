<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../includes/ShareAccess.php';

function checkAccess(bool $expected, array $share): void
{
    if (ShareAccess::allowed($share) !== $expected) throw new RuntimeException('Unexpected share permission');
}

$_SESSION = [];
$share = ['id' => 3, 'token' => bin2hex(random_bytes(32)), 'password_hash' => password_hash('test only', PASSWORD_DEFAULT)];
checkAccess(false, $share);
$_SESSION['share_link_access'][3] = time() + 900;
checkAccess(false, $share);
ShareAccess::grant($share);
checkAccess(true, $share);
checkAccess(false, array_replace($share, ['id' => 4]));
checkAccess(false, array_replace($share, ['password_hash' => password_hash('changed', PASSWORD_DEFAULT)]));
ShareAccess::grant($share);
checkAccess(false, array_replace($share, ['token' => bin2hex(random_bytes(32))]));
ShareAccess::grant($share);
$_SESSION['share_link_access'][3]['expires'] = time();
checkAccess(false, $share);
checkAccess(true, array_replace($share, ['password_hash' => null]));
unset($share['password_hash']);
checkAccess(false, $share);
$publicShare = ['id' => 7, 'token' => bin2hex(random_bytes(32)), 'password_hash' => null];
ShareAccess::markNoticeDisplayed($publicShare);
ShareAccess::requireNotice($publicShare);
for ($id = 8; $id <= 39; $id++) {
    ShareAccess::markNoticeDisplayed(array_replace($publicShare, ['id' => $id]));
}
if (count($_SESSION['share_access_notices']) !== 32 || isset($_SESSION['share_access_notices'][7])) {
    throw new RuntimeException('Unexpected share notice retention');
}
echo "Share access OK\n";

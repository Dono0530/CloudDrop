<?php
declare(strict_types=1);
// Optional MariaDB integration test. Only connection-local temporary tables are used.
if (PHP_SAPI !== 'cli' || getenv('CLOUDDROP_TEST_TEMP_TABLES') !== '1') exit;
require __DIR__ . '/../config/init.php';
$db = Database::getInstance();
$db->execute('CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, pseudo VARCHAR(32), role VARCHAR(16), session_version INT, email VARCHAR(254), email_verified_at DATETIME)');
$db->execute('CREATE TEMPORARY TABLE oauth_accounts (user_id INT, provider VARCHAR(16), email VARCHAR(254), email_verified INT)');
$db->execute("INSERT INTO users VALUES (42,'sample','user',3,NULL,NULL),(43,'Dono0530','super_admin',1,NULL,NULL)");
$refresh = new ReflectionMethod(SiteControl::class, 'refreshSessionRole');
$_SESSION = ['user_id'=>42,'session_version'=>3];
$refresh->invoke(null);
if (Mailer::enabled()) {
    if (empty($_SESSION['needs_email_verification'])) throw new RuntimeException('Unverified account allowed');
    $db->execute("INSERT INTO oauth_accounts VALUES (42,'google','a@example.invalid',1)");
    $refresh->invoke(null);
    if ($_SESSION['needs_email_verification']) throw new RuntimeException('Verified Google email rejected');
    $db->execute("DELETE FROM oauth_accounts WHERE user_id = 42");
    $db->execute("UPDATE users SET email='a@example.invalid', email_verified_at=NOW() WHERE id=42");
    $refresh->invoke(null);
    if ($_SESSION['needs_email_verification']) throw new RuntimeException('Verified email rejected');
}
if (!Auth::isLoggedIn()) throw new RuntimeException('Valid session rejected');
$db->execute('UPDATE users SET session_version=session_version+1 WHERE id=42');
$refresh->invoke(null);
if (Auth::isLoggedIn()) throw new RuntimeException('Revoked session retained');
$_SESSION = ['user_id'=>43,'session_version'=>1];
$refresh->invoke(null);
if (Auth::isAdmin()) throw new RuntimeException('Unexpected administrator access');
$db->execute('CREATE TEMPORARY TABLE site_settings (missing_columns INT)');
try {
    SiteControl::settings();
    throw new LogicException('Settings query failed open');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'Security policy unavailable') throw $e;
}
try {
    SiteControl::isUserBanned(42);
    throw new LogicException('Ban query failed open');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'Security policy unavailable') throw $e;
}
echo "Session revocation, role and SQL failure tests OK\n";

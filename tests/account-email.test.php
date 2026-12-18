<?php
declare(strict_types=1);
// MariaDB: temporary tables shadow the real tables for this connection only.
if (PHP_SAPI !== 'cli' || getenv('CLOUDDROP_TEST_TEMP_TABLES') !== '1') exit;
require __DIR__ . '/../config/init.php';
if (!Mailer::enabled()) throw new RuntimeException('Mail configuration required');
$db = Database::getInstance();
$db->execute("CREATE TEMPORARY TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, pseudo VARCHAR(32) UNIQUE,
    mdp VARCHAR(255), role VARCHAR(24), password_auth_enabled TINYINT DEFAULT 1, avatar_filename VARCHAR(255), email VARCHAR(254) UNIQUE, email_verified_at DATETIME,
    session_version INT DEFAULT 0, created_at DATETIME)");
$db->execute("CREATE TEMPORARY TABLE oauth_accounts (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, provider VARCHAR(20), provider_subject VARCHAR(64),
    email VARCHAR(254), email_verified TINYINT, created_at DATETIME)");
$db->execute("CREATE TEMPORARY TABLE email_tokens (token_hash CHAR(64), user_id INT, purpose VARCHAR(12),
    email VARCHAR(254), session_version INT, expires_at DATETIME)");
$db->execute("CREATE TEMPORARY TABLE email_attempts (scope_hash CHAR(64), attempted_at DATETIME)");
$password = bin2hex(random_bytes(16));
// Block mail delivery through the normal verification throttle.
foreach (['first', 'google', 'pending'] as $name) {
    for ($i = 0; $i < 3; $i++) {
        $db->execute('INSERT INTO email_attempts (scope_hash, attempted_at) VALUES (?, NOW())',
            [hash('sha256', "verify:email:$name@example.invalid")]);
    }
}
$result = Auth::register('firstUser', $password, $password, ' First@example.invalid ');
if (!$result['success']) throw new RuntimeException('Initial registration failed');
$user = $db->fetchOne('SELECT * FROM users WHERE pseudo = ?', ['firstUser']);
if ($user['email'] !== 'first@example.invalid' || $user['email_verified_at'] !== null) {
    throw new RuntimeException('Email reservation failed');
}
$db->execute("INSERT INTO oauth_accounts (user_id, provider, provider_subject, email, email_verified, created_at)
    VALUES (?, 'google', '123456789', 'google@example.invalid', 1, NOW())", [$user['id']]);
$db->execute("INSERT INTO email_tokens (token_hash, user_id, purpose, email, session_version, expires_at)
    VALUES (?, ?, 'verify', 'pending@example.invalid', ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))",
    [hash('sha256', random_bytes(32)), $user['id'], $user['session_version']]);
foreach (['FIRST', 'google', 'pending'] as $name) {
    $result = Auth::register('test' . $name, $password, $password, "$name@example.invalid");
    if ($result['success'] || !str_contains($result['error'], 'déjà utilisée')) {
        throw new RuntimeException("Duplicate not detected for $name");
    }
}
if ((int)$db->fetchOne('SELECT COUNT(*) AS n FROM users')['n'] !== 1) throw new RuntimeException('Extra user');
echo "Email uniqueness OK\n";

$db->execute("CREATE TEMPORARY TABLE activity_log (user_id INT, action VARCHAR(64), details VARCHAR(255),
    ip_address VARCHAR(64), created_at DATETIME)");
$claims = ['sub' => 'test-sub', 'email' => 'Sample@example.invalid', 'email_verified' => true, 'name' => 'Sample'];
$googleId = (int)GoogleOAuth::findOrCreateUser($claims)['id'];
$assertAddress = static function (string $expected) use ($db, $googleId): void {
    $row = $db->fetchOne('SELECT email, email_verified_at FROM users WHERE id = ?', [$googleId]);
    if ($row['email'] !== $expected || !$row['email_verified_at']) throw new RuntimeException('Unexpected security email');
};
$assertAddress('sample@example.invalid');
$db->execute('UPDATE users SET email=NULL, email_verified_at=NULL WHERE id=?', [$googleId]);
GoogleOAuth::findOrCreateUser($claims);
$assertAddress('sample@example.invalid');
GoogleOAuth::enablePasswordAuth($googleId, $claims, password_hash($password, PASSWORD_DEFAULT));
GoogleOAuth::unlinkAccount($googleId);
$assertAddress('sample@example.invalid');
$db->execute("UPDATE users SET email='other@example.invalid' WHERE id=?", [$googleId]);
GoogleOAuth::linkAccount($googleId, $claims);
$assertAddress('other@example.invalid');
$db->execute('UPDATE users SET email=NULL, email_verified_at=NULL WHERE id=?', [$googleId]);
$db->execute('UPDATE oauth_accounts SET email_verified=0 WHERE user_id=?', [$googleId]);
try {
    GoogleOAuth::unlinkAccount($googleId);
    throw new RuntimeException('Unverified Google email accepted');
} catch (DomainException $expected) {}
$db->execute('UPDATE oauth_accounts SET email_verified=1 WHERE user_id=?', [$googleId]);
GoogleOAuth::unlinkAccount($googleId);
$assertAddress('sample@example.invalid');
echo "Google email, login, linking and unlinking OK\n";

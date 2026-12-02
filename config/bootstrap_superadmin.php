<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/Database.php';

$password = getenv('CLOUDDROP_SUPERADMIN_PASSWORD');
if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
    fwrite(STDERR, "Définissez CLOUDDROP_SUPERADMIN_PASSWORD (12 caractères minimum, 72 octets maximum).\n");
    exit(1);
}

$db = Database::getInstance();
$existing = $db->fetchOne("SELECT id FROM users WHERE LOWER(pseudo) = 'dono0530' LIMIT 1");
if ($existing) {
    fwrite(STDERR, "Le compte Dono0530 existe déjà. La migration le met à niveau sans changer son mot de passe.\n");
    exit(1);
}
$superAdmin = $db->fetchOne("SELECT id FROM users WHERE role = 'super_admin' LIMIT 1");
if ($superAdmin) {
    fwrite(STDERR, "Un compte superadmin existe déjà ; aucun nouveau compte n'a été créé.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT, ['cost' => defined('BCRYPT_COST') ? BCRYPT_COST : 12]);
if (!is_string($hash)) {
    fwrite(STDERR, "Impossible de créer le hash du mot de passe.\n");
    exit(1);
}
$db->insert(
    "INSERT INTO users (pseudo, mdp, role, is_banned, created_at) VALUES ('Dono0530', ?, 'super_admin', 0, NOW())",
    [$hash]
);
fwrite(STDOUT, "Le compte superadmin Dono0530 a été créé. Supprimez immédiatement la variable CLOUDDROP_SUPERADMIN_PASSWORD.\n");

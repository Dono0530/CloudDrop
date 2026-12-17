-- Migration unique et relançable pour mettre une base existante au schéma CloudDrop actuel.
-- Sauvegardez la base avant exécution. Sélectionnez d'abord la base cible.
SET @db_name = DATABASE();
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'shares' AND COLUMN_NAME = 'password_hash') = 0,
    'ALTER TABLE shares ADD COLUMN password_hash VARCHAR(255) DEFAULT NULL AFTER expires_at',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

-- Connexion OpenID Connect et comptes Google sans mot de passe local.
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'password_auth_enabled') = 0,
    'ALTER TABLE users ADD COLUMN password_auth_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER mdp',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

CREATE TABLE IF NOT EXISTS oauth_accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    provider VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider_subject VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    email_verified TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_oauth_provider_subject (provider, provider_subject),
    UNIQUE KEY uq_oauth_user_provider (user_id, provider),
    INDEX idx_oauth_provider_email (provider, email),
    CONSTRAINT fk_oauth_accounts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'shares' AND COLUMN_NAME = 'download_limit') = 0,
    'ALTER TABLE shares ADD COLUMN download_limit INT UNSIGNED DEFAULT NULL AFTER password_hash',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'shares' AND COLUMN_NAME = 'download_count') = 0,
    'ALTER TABLE shares ADD COLUMN download_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER download_limit',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

CREATE TABLE IF NOT EXISTS share_access_log (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    share_id INT NOT NULL,
    access_type ENUM('download', 'preview') NOT NULL DEFAULT 'download',
    accessed_at DATETIME NOT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    user_agent VARCHAR(255) NOT NULL DEFAULT '',
    INDEX idx_share_access_time (share_id, accessed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'share_access_log' AND COLUMN_NAME = 'access_type') = 0,
    'ALTER TABLE share_access_log ADD COLUMN access_type ENUM(''download'', ''preview'') NOT NULL DEFAULT ''download'' AFTER share_id',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

CREATE TABLE IF NOT EXISTS share_password_attempts (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    share_id INT NOT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    attempted_at DATETIME NOT NULL,
    INDEX idx_share_password_attempt (share_id, ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Gestion des bannissements de comptes
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_banned') = 0,
    'ALTER TABLE users ADD COLUMN is_banned TINYINT(1) NOT NULL DEFAULT 0 AFTER role',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'banned_until') = 0,
    'ALTER TABLE users ADD COLUMN banned_until DATETIME DEFAULT NULL AFTER is_banned',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'ban_reason') = 0,
    'ALTER TABLE users ADD COLUMN ban_reason VARCHAR(255) DEFAULT NULL AFTER banned_until',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

-- Photo de profil privée (le fichier reste dans uploads/avatars et est servi via PHP).
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'avatar_filename') = 0,
    'ALTER TABLE users ADD COLUMN avatar_filename VARCHAR(80) DEFAULT NULL',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'storage_quota_bytes') = 0,
    'ALTER TABLE users ADD COLUMN storage_quota_bytes BIGINT UNSIGNED DEFAULT NULL AFTER avatar_filename',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'activity_log' AND COLUMN_NAME = 'folder_id') = 0,
    'ALTER TABLE activity_log ADD COLUMN folder_id INT DEFAULT NULL AFTER ip_address, ADD INDEX idx_activity_folder (folder_id)',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'activity_log' AND COLUMN_NAME = 'related_folder_id') = 0,
    'ALTER TABLE activity_log ADD COLUMN related_folder_id INT DEFAULT NULL AFTER folder_id, ADD INDEX idx_activity_related_folder (related_folder_id)',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

-- Options de maintenance et contrôles du service
CREATE TABLE IF NOT EXISTS site_settings (
    setting_key VARCHAR(100) PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES
    ('maintenance_mode', '0'),
    ('uploads_disabled', '0'),
    ('downloads_disabled', '0'),
    ('maintenance_message', 'Le service est temporairement indisponible pour maintenance.');

-- Migration CloudDrop : partages nominatifs et superadmin Dono0530.
-- À exécuter sur la base CloudDrop existante après sauvegarde. Relançable sans doublons.
SET @db_name = DATABASE();

-- État intermédiaire : accepte les anciennes valeurs le temps de les convertir.
ALTER TABLE users MODIFY COLUMN role ENUM('user', 'admin', 'superadmin', 'super_admin') NOT NULL DEFAULT 'user';
UPDATE users SET role = 'super_admin' WHERE role = 'superadmin';
ALTER TABLE users MODIFY COLUMN role ENUM('user', 'admin', 'super_admin') NOT NULL DEFAULT 'user';

CREATE TABLE IF NOT EXISTS folder_shares (
    id INT AUTO_INCREMENT PRIMARY KEY,
    folder_id INT NOT NULL,
    owner_id INT NOT NULL,
    recipient_id INT NOT NULL,
    permission ENUM('read', 'write') NOT NULL DEFAULT 'read',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_folder_recipient (folder_id, recipient_id),
    INDEX idx_folder_share_recipient (recipient_id),
    INDEX idx_folder_share_owner (owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'login_attempts' AND INDEX_NAME = 'idx_username_time') = 0,
    'ALTER TABLE login_attempts ADD INDEX idx_username_time (username, attempted_at)',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'share_access_log' AND INDEX_NAME = 'idx_share_preview_rate') = 0,
    'ALTER TABLE share_access_log ADD INDEX idx_share_preview_rate (share_id, ip_address, access_type, accessed_at)',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

-- Ne jamais attribuer un rôle à partir d'un pseudo.


-- Les anciens fichiers publics deviennent privés. Le mode public est ensuite supprimé.
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'is_public') > 0,
    'UPDATE files SET is_public = 0',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND INDEX_NAME = 'idx_is_public') > 0,
    'ALTER TABLE files DROP INDEX idx_is_public',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'is_public') > 0,
    'ALTER TABLE files DROP COLUMN is_public',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

-- Type MIME détecté par finfo lors du nouvel upload; les anciens fichiers sont téléchargés en octet-stream.
ALTER TABLE files
    ADD COLUMN IF NOT EXISTS mime_type VARCHAR(127) NOT NULL DEFAULT 'application/octet-stream' AFTER file_extension;

-- Le risque est une indication destinée aux utilisateurs; SHA-256 couvre le contenu clair.
ALTER TABLE files
    ADD COLUMN IF NOT EXISTS risk_level ENUM('normal', 'elevated') NOT NULL DEFAULT 'normal' AFTER mime_type,
    ADD COLUMN IF NOT EXISTS sha256 CHAR(64) DEFAULT NULL AFTER risk_level;
UPDATE files SET risk_level = 'elevated'
WHERE LOWER(file_extension) REGEXP '^(exe|msi|msix|appx|msu|msp|apk|aab|ipa|app|dmg|pkg|deb|rpm|appimage|run|bin|jar|war|ear|com|scr|dll|so|dylib|sys|drv|ocx|elf|bat|cmd|sh|bash|zsh|fish|ps1|psm1|vbs|vbe|wsf|wsh|hta|php|php3|php4|php5|php7|php8|phtml|pht|phtm|phar|cgi|fcgi|asp|aspx|jsp|jspx|js|mjs|cjs|jsx|ts|tsx|py|pyw|pyc|pyo|rb|rake|pl|pm|perl|lua|r|dart|sql|reg|desktop|lnk|url|webloc|scf|doc|dot|xls|xlt|xla|xll|xlsb|xlam|ppt|pot|pps|ppa|ppam|docm|xlsm|pptm|dotm|xltm|potm|zip|rar|7z|tar|tgz|gz|bz2|xz|zst|lz|lz4|br|cab|iso|arj|ace|lzh|z|torrent|whl|egg|xpi|crx|vsix|wasm|swf|img|vhd|vhdx|html|htm|xhtml|svg|svgz|xml|xsl|xslt|mht|mhtml|htaccess)$';
SET @has_plain_sha = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'files' AND COLUMN_NAME = 'plain_sha256');
SET @sql = IF(@has_plain_sha > 0,
    "UPDATE files SET sha256 = plain_sha256 WHERE sha256 IS NULL AND plain_sha256 REGEXP '^[a-f0-9]{64}$'",
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;
-- Préférence graphique du compte
SET @style_sql = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'ui_style'), 'SELECT 1', 'ALTER TABLE users ADD COLUMN ui_style VARCHAR(16) NOT NULL DEFAULT ''graphite''');
PREPARE style_stmt FROM @style_sql;
EXECUTE style_stmt;
DEALLOCATE PREPARE style_stmt;

-- Version des sessions et politique de partage par défaut.
ALTER TABLE users ADD COLUMN IF NOT EXISTS session_version BIGINT UNSIGNED NOT NULL DEFAULT 0;
INSERT INTO site_settings (setting_key, setting_value) VALUES ('block_elevated_share_links','0')
 ON DUPLICATE KEY UPDATE setting_value=setting_value;
ALTER TABLE files DROP INDEX IF EXISTS idx_scan_queue;
ALTER TABLE files DROP COLUMN IF EXISTS scan_status, DROP COLUMN IF EXISTS scan_checked_at;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS email_verified_at DATETIME DEFAULT NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_users_email (email);

CREATE TABLE IF NOT EXISTS email_tokens (
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    user_id INT NOT NULL,
    purpose ENUM('verify', 'reset') NOT NULL,
    email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    session_version BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    UNIQUE KEY uq_email_token_user (user_id, purpose),
    CONSTRAINT fk_email_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS email_attempts (
    scope_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attempted_at DATETIME NOT NULL,
    INDEX idx_email_attempt_scope (scope_hash, attempted_at),
    INDEX idx_email_attempt_time (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

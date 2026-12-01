-- Migration CloudDrop : partages nominatifs et superadmin Dono0530.
-- À exécuter sur la base CloudDrop existante après sauvegarde. Relançable sans doublons.
SET @db_name = DATABASE();

SET @role_type = (
    SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'
    LIMIT 1
);
SET @sql = IF(
    @role_type IS NOT NULL AND LOCATE('superadmin', @role_type) = 0,
    'ALTER TABLE users MODIFY COLUMN role ENUM(''user'', ''admin'', ''superadmin'') NOT NULL DEFAULT ''user''',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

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

-- Élève le compte préexistant ; ne crée aucun mot de passe ni compte à l'insu de l'administrateur.
UPDATE users
SET role = 'superadmin', is_banned = 0, banned_until = NULL, ban_reason = NULL
WHERE LOWER(pseudo) = 'dono0530';

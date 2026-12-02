-- CloudDrop — rôles super_admin et fondation du chiffrement au repos.
-- À exécuter avant d'activer ENCRYPTION_REQUIRED dans config/config.php.
-- Réexécutable sans perte de données : les anciennes données restent marquées "legacy"
-- jusqu'à leur conversion par php bin/migrate_encryption.php.

-- Le type intermédiaire permet de convertir les installations déjà en "superadmin".
ALTER TABLE users MODIFY COLUMN role ENUM('user', 'admin', 'superadmin', 'super_admin') NOT NULL DEFAULT 'user';
UPDATE users SET role = 'super_admin', is_banned = 0, banned_until = NULL, ban_reason = NULL
WHERE LOWER(pseudo) = 'dono0530' OR role = 'superadmin';
ALTER TABLE users MODIFY COLUMN role ENUM('user', 'admin', 'super_admin') NOT NULL DEFAULT 'user';

SET @db_name = DATABASE();

SET @has_column = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'original_name_encrypted');
SET @sql = IF(@has_column = 0, 'ALTER TABLE files ADD COLUMN original_name_encrypted TEXT NULL AFTER original_name', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @has_column = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'encryption_state');
SET @sql = IF(@has_column = 0, "ALTER TABLE files ADD COLUMN encryption_state VARCHAR(20) NOT NULL DEFAULT 'legacy' AFTER deleted_by", 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @has_column = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'encryption_version');
SET @sql = IF(@has_column = 0, 'ALTER TABLE files ADD COLUMN encryption_version TINYINT UNSIGNED NULL AFTER encryption_state', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @has_column = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'encryption_block_size');
SET @sql = IF(@has_column = 0, 'ALTER TABLE files ADD COLUMN encryption_block_size INT UNSIGNED NULL AFTER encryption_version', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @has_column = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'encrypted_dek');
SET @sql = IF(@has_column = 0, 'ALTER TABLE files ADD COLUMN encrypted_dek TEXT NULL AFTER encryption_block_size', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @has_column = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'plain_sha256');
SET @sql = IF(@has_column = 0, 'ALTER TABLE files ADD COLUMN plain_sha256 CHAR(64) NULL AFTER encrypted_dek', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_column = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'folders' AND COLUMN_NAME = 'name_encrypted');
SET @sql = IF(@has_column = 0, 'ALTER TABLE folders ADD COLUMN name_encrypted TEXT NULL AFTER name', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @has_column = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'folders' AND COLUMN_NAME = 'encryption_version');
SET @sql = IF(@has_column = 0, 'ALTER TABLE folders ADD COLUMN encryption_version TINYINT UNSIGNED NULL AFTER name_encrypted', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Évite les valeurs ambiguës durant la migration ; le script CLI remplacera aussi les noms en clair.
UPDATE files SET encryption_state = 'legacy' WHERE encryption_state IS NULL OR encryption_state = '';

-- Les anciens journaux pouvaient conserver les noms des fichiers privés.
UPDATE activity_log
SET details = CASE action
    WHEN 'upload' THEN 'Fichier ajouté'
    WHEN 'delete' THEN 'Fichier supprimé'
    WHEN 'move' THEN 'Fichier déplacé'
    ELSE details
END
WHERE action IN ('upload', 'delete', 'move');


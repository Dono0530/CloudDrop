-- CloudDrop — photo de profil privée, servie uniquement par php/avatar.php.
-- Relançable sans perte de données. Exécutez après avoir sauvegardé la base.
SET @db_name = DATABASE();
SET @has_column = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'avatar_filename'
);
SET @sql = IF(
    @has_column = 0,
    'ALTER TABLE users ADD COLUMN avatar_filename VARCHAR(80) DEFAULT NULL',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

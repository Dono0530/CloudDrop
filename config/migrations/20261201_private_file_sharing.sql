-- Convertit les anciens fichiers publics en fichiers privés et retire le mode public.
-- Migration idempotente : sélectionnez la base CloudDrop et sauvegardez-la avant exécution.
SET @db_name = DATABASE();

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

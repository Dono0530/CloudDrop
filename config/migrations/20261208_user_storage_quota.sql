-- Quota de stockage optionnel par compte. NULL signifie que le quota global s'applique.
SET @db_name = DATABASE();
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'storage_quota_bytes') = 0,
    'ALTER TABLE users ADD COLUMN storage_quota_bytes BIGINT UNSIGNED DEFAULT NULL AFTER avatar_filename',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql;
EXECUTE clouddrop_stmt;
DEALLOCATE PREPARE clouddrop_stmt;

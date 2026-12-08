-- Ajoute le contexte de dossier nécessaire pour filtrer les activités partagées.
SET @db_name = DATABASE();

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'activity_log' AND COLUMN_NAME = 'folder_id') = 0,
    'ALTER TABLE activity_log ADD COLUMN folder_id INT DEFAULT NULL AFTER ip_address, ADD INDEX idx_activity_folder (folder_id)',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql;
EXECUTE clouddrop_stmt;
DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'activity_log' AND COLUMN_NAME = 'related_folder_id') = 0,
    'ALTER TABLE activity_log ADD COLUMN related_folder_id INT DEFAULT NULL AFTER folder_id, ADD INDEX idx_activity_related_folder (related_folder_id)',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql;
EXECUTE clouddrop_stmt;
DEALLOCATE PREPARE clouddrop_stmt;

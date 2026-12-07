-- MIME réel déterminé à l'upload. La valeur par défaut conserve des réponses
-- sûres pour les anciens fichiers qui n'ont pas de type vérifié.
SET @db_name = DATABASE();
SET @has_column = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'mime_type'
);
SET @sql = IF(
    @has_column = 0,
    "ALTER TABLE files ADD COLUMN mime_type VARCHAR(127) NOT NULL DEFAULT 'application/octet-stream' AFTER file_extension",
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

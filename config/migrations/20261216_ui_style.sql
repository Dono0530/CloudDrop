-- Préférence graphique du compte
SET @style_sql = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'ui_style'), 'SELECT 1', 'ALTER TABLE users ADD COLUMN ui_style VARCHAR(16) NOT NULL DEFAULT ''graphite''');
PREPARE style_stmt FROM @style_sql;
EXECUTE style_stmt;
DEALLOCATE PREPARE style_stmt;

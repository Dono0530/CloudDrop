-- Version des sessions et politique de partage par défaut.
ALTER TABLE users ADD COLUMN IF NOT EXISTS session_version BIGINT UNSIGNED NOT NULL DEFAULT 0;
INSERT INTO site_settings (setting_key, setting_value) VALUES ('block_elevated_share_links','0')
 ON DUPLICATE KEY UPDATE setting_value=setting_value;

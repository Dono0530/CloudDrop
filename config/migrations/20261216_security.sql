-- MariaDB. Deploy before updating PHP. Existing files enter the scan queue.
ALTER TABLE users ADD COLUMN IF NOT EXISTS session_version BIGINT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE files
 ADD COLUMN IF NOT EXISTS scan_status VARCHAR(16) NOT NULL DEFAULT 'pending',
 ADD COLUMN IF NOT EXISTS scan_checked_at DATETIME DEFAULT NULL,
 ADD INDEX IF NOT EXISTS idx_scan_queue (scan_status, scan_checked_at, id);
INSERT INTO site_settings (setting_key, setting_value) VALUES ('block_elevated_share_links','1')
 ON DUPLICATE KEY UPDATE setting_value='1';

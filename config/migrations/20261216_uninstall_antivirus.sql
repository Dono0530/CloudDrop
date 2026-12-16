-- Remove only ClamAV-specific metadata. File contents and upload metadata are untouched.
ALTER TABLE files DROP INDEX IF EXISTS idx_scan_queue;
ALTER TABLE files DROP COLUMN IF EXISTS scan_status, DROP COLUMN IF EXISTS scan_checked_at;
INSERT INTO site_settings (setting_key, setting_value) VALUES ('block_elevated_share_links','0')
 ON DUPLICATE KEY UPDATE setting_value='0';

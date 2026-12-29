CREATE TABLE IF NOT EXISTS sync_invitations (
 group_id BIGINT NOT NULL,
 user_id INT NOT NULL,
 permission ENUM('read','write') NOT NULL DEFAULT 'read',
 status ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
 PRIMARY KEY(group_id,user_id),
 FOREIGN KEY(group_id) REFERENCES sync_groups(id) ON DELETE CASCADE,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS sync_guests (
 group_id BIGINT NOT NULL,
 user_id INT NOT NULL,
 device_id BIGINT NOT NULL,
 last_sync DATETIME NULL,
 last_error VARCHAR(120) NULL,
 PRIMARY KEY(group_id,device_id),
 FOREIGN KEY(group_id,user_id) REFERENCES sync_invitations(group_id,user_id) ON DELETE CASCADE,
 FOREIGN KEY(user_id,device_id) REFERENCES sync_devices(user_id,id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS pending_guest (
 group_id BIGINT NOT NULL,
 device_id BIGINT NOT NULL,
 entry_id BIGINT NOT NULL,
 revision BIGINT NOT NULL,
 queued_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY(group_id,device_id,entry_id),
 INDEX next_guest(device_id,group_id,queued_at,entry_id),
 FOREIGN KEY(group_id,device_id) REFERENCES sync_guests(group_id,device_id) ON DELETE CASCADE,
 FOREIGN KEY(group_id,entry_id) REFERENCES sync_entries(group_id,id) ON DELETE CASCADE
) ENGINE=InnoDB;

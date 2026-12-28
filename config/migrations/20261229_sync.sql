-- CloudDrop Sync v1. Run after schema.sql on the CloudDrop database.
CREATE TABLE IF NOT EXISTS sync_devices (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    name VARCHAR(80) NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    session_version BIGINT UNSIGNED NOT NULL,
    last_seen DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY (user_id,name),
    UNIQUE KEY (user_id,id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_groups (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    name VARCHAR(80) NOT NULL,
    file_name VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY (user_id,name),
    UNIQUE KEY (user_id,id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_members (
    user_id INT NOT NULL,
    group_id BIGINT NOT NULL,
    device_id BIGINT NOT NULL,
    last_error VARCHAR(120) NULL,
    last_sync DATETIME NULL,
    PRIMARY KEY (group_id,device_id),
    FOREIGN KEY (user_id,group_id) REFERENCES sync_groups(user_id,id) ON DELETE CASCADE,
    FOREIGN KEY (user_id,device_id) REFERENCES sync_devices(user_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_entries (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT NOT NULL,
    path_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    relative_path TEXT NOT NULL,
    revision BIGINT NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    manifest MEDIUMTEXT NOT NULL,
    size_bytes BIGINT NOT NULL,
    deleted TINYINT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY (group_id,path_hash),
    UNIQUE KEY (group_id,id),
    FOREIGN KEY (group_id) REFERENCES sync_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pending_sync (
    group_id BIGINT NOT NULL,
    device_id BIGINT NOT NULL,
    entry_id BIGINT NOT NULL,
    revision BIGINT NOT NULL,
    queued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (group_id,device_id,entry_id),
    INDEX next_delivery (device_id,group_id,queued_at,entry_id),
    FOREIGN KEY (group_id,device_id) REFERENCES sync_members(group_id,device_id) ON DELETE CASCADE,
    FOREIGN KEY (group_id,entry_id) REFERENCES sync_entries(group_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_blocks (
    group_id BIGINT NOT NULL,
    hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    size_bytes INT NOT NULL,
    ciphertext MEDIUMBLOB NOT NULL,
    touched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id,hash),
    INDEX garbage (touched_at),
    FOREIGN KEY (group_id) REFERENCES sync_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_refs (
    group_id BIGINT NOT NULL,
    entry_id BIGINT NOT NULL,
    hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (group_id,entry_id,hash),
    FOREIGN KEY (group_id,entry_id) REFERENCES sync_entries(group_id,id) ON DELETE CASCADE,
    FOREIGN KEY (group_id,hash) REFERENCES sync_blocks(group_id,hash) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

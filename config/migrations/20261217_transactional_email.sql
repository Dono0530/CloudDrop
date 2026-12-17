ALTER TABLE users
    ADD COLUMN IF NOT EXISTS email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS email_verified_at DATETIME DEFAULT NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_users_email (email);

CREATE TABLE IF NOT EXISTS email_tokens (
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    user_id INT NOT NULL,
    purpose ENUM('verify', 'reset') NOT NULL,
    email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    session_version BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    UNIQUE KEY uq_email_token_user (user_id, purpose),
    CONSTRAINT fk_email_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS email_attempts (
    scope_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attempted_at DATETIME NOT NULL,
    INDEX idx_email_attempt_scope (scope_hash, attempted_at),
    INDEX idx_email_attempt_time (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

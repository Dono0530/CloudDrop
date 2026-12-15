-- Identités Google liées et comptes sans mot de passe local; migration relançable.
SET @db_name = DATABASE();
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'password_auth_enabled') = 0,
    'ALTER TABLE users ADD COLUMN password_auth_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER mdp',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

CREATE TABLE IF NOT EXISTS oauth_accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    provider VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider_subject VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    email_verified TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_oauth_provider_subject (provider, provider_subject),
    UNIQUE KEY uq_oauth_user_provider (user_id, provider),
    INDEX idx_oauth_provider_email (provider, email),
    CONSTRAINT fk_oauth_accounts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

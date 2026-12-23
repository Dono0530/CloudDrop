-- ═══════════════════════════════════════════════════════════════
-- SCHÉMA BASE DE DONNÉES - Drive Partagé
-- ═══════════════════════════════════════════════════════════════

-- Table des utilisateurs
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pseudo VARCHAR(50) NOT NULL UNIQUE,
    session_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
    mdp VARCHAR(255) NOT NULL,
    password_auth_enabled TINYINT(1) NOT NULL DEFAULT 1,
    email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT NULL,
    email_verified_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_users_email (email),
    role ENUM('user', 'admin', 'super_admin') NOT NULL DEFAULT 'user',
    is_banned TINYINT(1) NOT NULL DEFAULT 0,
    banned_until DATETIME DEFAULT NULL,
    ban_reason VARCHAR(255) DEFAULT NULL,
    avatar_filename VARCHAR(80) DEFAULT NULL,
    ui_style VARCHAR(16) NOT NULL DEFAULT 'graphite',
    storage_quota_bytes BIGINT UNSIGNED DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pseudo (pseudo),
    INDEX idx_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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

-- Identités OAuth : l'identifiant Google stable est le sujet OIDC, jamais l'adresse courriel.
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

-- Table des dossiers
CREATE TABLE IF NOT EXISTS folders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    name_encrypted TEXT DEFAULT NULL,
    encryption_version TINYINT UNSIGNED DEFAULT 1,
    user_id INT NOT NULL,
    parent_id INT DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_id (user_id),
    INDEX idx_parent_id (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Partages nominatifs de dossiers (lecture ou écriture)
CREATE TABLE IF NOT EXISTS folder_shares (
    id INT AUTO_INCREMENT PRIMARY KEY,
    folder_id INT NOT NULL,
    owner_id INT NOT NULL,
    recipient_id INT NOT NULL,
    permission ENUM('read', 'write') NOT NULL DEFAULT 'read',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_folder_recipient (folder_id, recipient_id),
    INDEX idx_folder_share_recipient (recipient_id),
    INDEX idx_folder_share_owner (owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Table des fichiers uploadés
CREATE TABLE IF NOT EXISTS files (
    id INT AUTO_INCREMENT PRIMARY KEY,
    filename VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    original_name_encrypted TEXT DEFAULT NULL,
    user_id INT NOT NULL,
    file_size BIGINT NOT NULL DEFAULT 0,
    file_extension VARCHAR(20) DEFAULT '',
    mime_type VARCHAR(127) NOT NULL DEFAULT 'application/octet-stream',
    risk_level ENUM('normal', 'elevated') NOT NULL DEFAULT 'normal',
    sha256 CHAR(64) DEFAULT NULL,
    ip_address VARCHAR(45) DEFAULT '',
    folder_id INT DEFAULT 0,
    uploaded_at DATETIME NOT NULL,
    deleted_at DATETIME DEFAULT NULL,
    deleted_by INT DEFAULT NULL,
    encryption_state VARCHAR(20) NOT NULL DEFAULT 'encrypted',
    encryption_version TINYINT UNSIGNED DEFAULT 1,
    encryption_block_size INT UNSIGNED DEFAULT 65536,
    encrypted_dek TEXT DEFAULT NULL,
    plain_sha256 CHAR(64) DEFAULT NULL,
    INDEX idx_user_id (user_id),
    INDEX idx_uploaded_at (uploaded_at),
    INDEX idx_deleted_at (deleted_at),
    INDEX idx_folder_id (folder_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Table des liens de partage
CREATE TABLE IF NOT EXISTS shares (
    id INT AUTO_INCREMENT PRIMARY KEY,
    token VARCHAR(64) NOT NULL UNIQUE,
    file_id INT NOT NULL,
    user_id INT NOT NULL,
    expires_at DATETIME NOT NULL,
    password_hash VARCHAR(255) DEFAULT NULL,
    download_limit INT UNSIGNED DEFAULT NULL,
    download_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_token (token),
    INDEX idx_file_id (file_id),
    INDEX idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Historique des téléchargements via liens de partage
CREATE TABLE IF NOT EXISTS share_access_log (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    share_id INT NOT NULL,
    access_type ENUM('download', 'preview') NOT NULL DEFAULT 'download',
    accessed_at DATETIME NOT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    user_agent VARCHAR(255) NOT NULL DEFAULT '',
    INDEX idx_share_access_time (share_id, accessed_at),
    INDEX idx_share_preview_rate (share_id, ip_address, access_type, accessed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Limitation des erreurs de mot de passe sur les liens publics
CREATE TABLE IF NOT EXISTS share_password_attempts (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    share_id INT NOT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    attempted_at DATETIME NOT NULL,
    INDEX idx_share_password_attempt (share_id, ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Table des tentatives de connexion
CREATE TABLE IF NOT EXISTS login_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL,
    username VARCHAR(100) DEFAULT '',
    attempted_at DATETIME NOT NULL,
    INDEX idx_ip_time (ip_address, attempted_at),
    INDEX idx_username_time (username, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Table du journal d'activité
CREATE TABLE IF NOT EXISTS activity_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    action VARCHAR(50) NOT NULL,
    details TEXT DEFAULT NULL,
    ip_address VARCHAR(45) DEFAULT '',
    folder_id INT DEFAULT NULL,
    related_folder_id INT DEFAULT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_user_id (user_id),
    INDEX idx_created_at (created_at),
    INDEX idx_action (action),
    INDEX idx_activity_folder (folder_id),
    INDEX idx_activity_related_folder (related_folder_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Réglages globaux administrables depuis le panneau d'administration
CREATE TABLE IF NOT EXISTS site_settings (
    setting_key VARCHAR(100) PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS api_keys (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    session_version BIGINT UNSIGNED NOT NULL,
    label VARCHAR(60) NOT NULL,
    digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    scope ENUM('upload','download','both') NOT NULL,
    expires_at DATETIME NOT NULL,
    last_used DATETIME NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

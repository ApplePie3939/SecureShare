CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(254) NOT NULL,
    email_normalized VARCHAR(254) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin','user') NOT NULL DEFAULT 'admin',
    status ENUM('active','disabled') NOT NULL DEFAULT 'active',
    last_login_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS user_mfa (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    secret_ciphertext VARBINARY(512) NOT NULL,
    enabled_at DATETIME(6) NOT NULL,
    last_accepted_step BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS auth_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email_fingerprint BINARY(32) NOT NULL,
    ip_address VARBINARY(16) NOT NULL,
    outcome ENUM('success','failure','blocked') NOT NULL,
    stage ENUM('password','totp') NOT NULL,
    attempted_at DATETIME(6) NOT NULL,
    INDEX (email_fingerprint, stage, attempted_at),
    INDEX (ip_address, stage, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS files (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_key CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
    extension VARCHAR(8) CHARACTER SET ascii NOT NULL,
    mime_type VARCHAR(127) CHARACTER SET ascii NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL,
    sha256 BINARY(32) NOT NULL,
    previewable BOOLEAN NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    INDEX (owner_id, created_at, id),
    INDEX (owner_id, original_name),
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS shares (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    file_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    token_hash BINARY(32) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NULL,
    expires_at DATETIME(6) NOT NULL,
    download_limit TINYINT UNSIGNED NULL,
    download_count INT UNSIGNED NOT NULL DEFAULT 0,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    CHECK (download_limit IN (1,3,5)),
    INDEX (expires_at),
    FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS access_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    share_id BIGINT UNSIGNED NULL,
    file_id BIGINT UNSIGNED NULL,
    file_name_snapshot VARCHAR(255) NULL,
    action ENUM('resolve','unlock','preview','download') NOT NULL,
    outcome ENUM('success','failure') NOT NULL,
    reason_code VARCHAR(64) CHARACTER SET ascii NOT NULL,
    ip_address VARBINARY(16) NOT NULL,
    user_agent VARCHAR(512) NULL,
    created_at DATETIME(6) NOT NULL,
    INDEX (created_at, id),
    INDEX (share_id, created_at),
    INDEX (action, outcome, created_at),
    FOREIGN KEY (share_id) REFERENCES shares(id) ON DELETE SET NULL,
    FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

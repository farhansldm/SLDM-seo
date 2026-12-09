SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS workspaces (
    id CHAR(36) PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    default_country_code CHAR(2) NOT NULL DEFAULT 'AU',
    default_location_code INT UNSIGNED NOT NULL DEFAULT 2036,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id CHAR(36) PRIMARY KEY,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(120) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS workspace_members (
    workspace_id CHAR(36) NOT NULL,
    user_id CHAR(36) NOT NULL,
    role ENUM('admin', 'seo_lead', 'analyst', 'content_writer') NOT NULL DEFAULT 'analyst',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (workspace_id, user_id),
    INDEX idx_member_user (user_id),
    CONSTRAINT fk_wm_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_wm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_sessions (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    workspace_id CHAR(36) NOT NULL,
    token_family_id CHAR(36) NOT NULL,
    refresh_token_hash CHAR(64) NOT NULL UNIQUE,
    ip_address VARCHAR(45) NOT NULL,
    user_agent VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_user_expires (user_id, expires_at),
    INDEX idx_family (token_family_id),
    CONSTRAINT fk_as_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_as_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_rate_limits (
    rate_key VARCHAR(128) PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL DEFAULT 1,
    window_expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS projects (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    domain VARCHAR(255) NOT NULL,
    name VARCHAR(150) NOT NULL,
    industry_tag VARCHAR(64) NOT NULL DEFAULT 'general',
    cms VARCHAR(64) NULL,
    business_category VARCHAR(120) NULL,
    primary_country VARCHAR(64) NULL,
    preferred_locale VARCHAR(16) NULL DEFAULT 'en-AU',
    target_location_code INT UNSIGNED NOT NULL DEFAULT 2036,
    target_language_code VARCHAR(10) NOT NULL DEFAULT 'en',
    target_locations_json JSON NULL,
    target_search_engines_json JSON NULL,
    status ENUM('active', 'paused') NOT NULL DEFAULT 'active',
    seo_score TINYINT UNSIGNED NULL,
    last_audit_at DATETIME NULL,
    gsc_property_uri VARCHAR(255) NULL,
    gsc_oauth_tokens_enc TEXT NULL,
    share_token CHAR(32) NULL UNIQUE,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_workspace_domain (workspace_id, domain),
    INDEX idx_project_workspace_status (workspace_id, status),
    CONSTRAINT fk_proj_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_heartbeats (
    service_key VARCHAR(64) PRIMARY KEY,
    last_ran_at DATETIME NOT NULL,
    meta_json JSON NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

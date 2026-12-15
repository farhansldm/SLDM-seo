SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Optional share-link expiry. Safe to skip if the column already exists on a re-import.
SET @share_expiry_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'projects'
      AND COLUMN_NAME = 'share_token_expires_at'
);
SET @share_expiry_sql := IF(
    @share_expiry_exists = 0,
    'ALTER TABLE projects ADD COLUMN share_token_expires_at DATETIME NULL AFTER share_token',
    'SELECT 1'
);
PREPARE share_expiry_stmt FROM @share_expiry_sql;
EXECUTE share_expiry_stmt;
DEALLOCATE PREPARE share_expiry_stmt;

CREATE TABLE IF NOT EXISTS keyword_groups (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NOT NULL,
    name VARCHAR(120) NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_kw_group (project_id, name),
    INDEX idx_kwg_ws (workspace_id, project_id),
    CONSTRAINT fk_kwg_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_kwg_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tracked_keywords (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NOT NULL,
    group_id CHAR(36) NULL,
    keyword VARCHAR(180) NOT NULL,
    search_volume INT UNSIGNED NULL,
    difficulty TINYINT UNSIGNED NULL,
    cpc DECIMAL(8,2) NULL,
    intent VARCHAR(32) NOT NULL DEFAULT 'commercial',
    device VARCHAR(16) NOT NULL DEFAULT 'desktop',
    location VARCHAR(64) NOT NULL DEFAULT '',
    language_code VARCHAR(10) NOT NULL DEFAULT 'en',
    source VARCHAR(40) NOT NULL DEFAULT 'manual',
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_tracked_kw (project_id, keyword, device, location),
    INDEX idx_tk_ws (workspace_id, project_id),
    CONSTRAINT fk_tk_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_tk_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    CONSTRAINT fk_tk_group FOREIGN KEY (group_id) REFERENCES keyword_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS keyword_rankings (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    keyword_id CHAR(36) NOT NULL,
    rank_position SMALLINT UNSIGNED NULL,
    source VARCHAR(40) NOT NULL DEFAULT 'import',
    recorded_at DATETIME NOT NULL,
    INDEX idx_kr_keyword_time (keyword_id, recorded_at),
    CONSTRAINT fk_kr_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_kr_keyword FOREIGN KEY (keyword_id) REFERENCES tracked_keywords(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS page_metrics (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NOT NULL,
    metric_date DATE NOT NULL,
    url VARCHAR(2048) NOT NULL,
    clicks INT UNSIGNED NOT NULL DEFAULT 0,
    impressions INT UNSIGNED NOT NULL DEFAULT 0,
    ctr DECIMAL(8,4) NOT NULL DEFAULT 0,
    average_position DECIMAL(8,2) NULL,
    organic_traffic INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    INDEX idx_pm_project_date (project_id, metric_date),
    CONSTRAINT fk_pm_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_pm_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS competitors (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NOT NULL,
    name VARCHAR(150) NOT NULL,
    domain VARCHAR(255) NOT NULL,
    priority VARCHAR(16) NOT NULL DEFAULT 'medium',
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_competitor_domain (project_id, domain),
    CONSTRAINT fk_comp_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_comp_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS competitor_keywords (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    competitor_id CHAR(36) NOT NULL,
    keyword VARCHAR(180) NOT NULL,
    rank_position SMALLINT UNSIGNED NULL,
    recorded_at DATETIME NOT NULL,
    INDEX idx_ck_competitor (competitor_id),
    CONSTRAINT fk_ck_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_ck_competitor FOREIGN KEY (competitor_id) REFERENCES competitors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS backlinks (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NOT NULL,
    source_url VARCHAR(2048) NOT NULL,
    target_url VARCHAR(2048) NOT NULL DEFAULT '',
    anchor_text VARCHAR(500) NOT NULL DEFAULT '',
    domain_authority SMALLINT UNSIGNED NULL,
    is_dofollow TINYINT(1) NOT NULL DEFAULT 1,
    discovered_at DATETIME NOT NULL,
    INDEX idx_bl_project (project_id, discovered_at),
    CONSTRAINT fk_bl_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_bl_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tasks (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'todo',
    priority VARCHAR(16) NOT NULL DEFAULT 'medium',
    category VARCHAR(32) NOT NULL DEFAULT 'technical_seo',
    assigned_to CHAR(36) NULL,
    deadline DATETIME NULL,
    created_by CHAR(36) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_tasks_ws (workspace_id, status),
    INDEX idx_tasks_assignee (assigned_to, status),
    CONSTRAINT fk_task_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_task_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
    CONSTRAINT fk_task_assignee FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_task_author FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS task_comments (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    task_id CHAR(36) NOT NULL,
    author_id CHAR(36) NULL,
    comment TEXT NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_tc_task (task_id, created_at),
    CONSTRAINT fk_tc_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_tc_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    CONSTRAINT fk_tc_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS task_attachments (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    task_id CHAR(36) NOT NULL,
    file_url VARCHAR(2048) NOT NULL,
    created_at DATETIME NOT NULL,
    CONSTRAINT fk_ta_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_ta_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alerts (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NULL,
    task_id CHAR(36) NULL,
    title VARCHAR(180) NOT NULL,
    severity VARCHAR(16) NOT NULL DEFAULT 'medium',
    status VARCHAR(16) NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL,
    resolved_at DATETIME NULL,
    INDEX idx_alerts_open (workspace_id, status),
    CONSTRAINT fk_alert_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_alert_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    user_id CHAR(36) NOT NULL,
    message VARCHAR(500) NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    INDEX idx_notes_user (user_id, is_read, created_at),
    CONSTRAINT fk_note_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_note_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_reports (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NULL,
    title VARCHAR(180) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    summary TEXT NOT NULL,
    report_data_json LONGTEXT NOT NULL,
    pdf_blob LONGBLOB NULL,
    approved_at DATETIME NULL,
    created_by CHAR(36) NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_reports_ws (workspace_id, created_at),
    CONSTRAINT fk_rep_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_rep_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
    CONSTRAINT fk_rep_author FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_research_drafts (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NULL,
    request_type VARCHAR(64) NOT NULL,
    instructions TEXT NOT NULL,
    output_text LONGTEXT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'completed',
    review_status VARCHAR(16) NOT NULL DEFAULT 'pending',
    provider VARCHAR(40) NOT NULL DEFAULT 'workspace-evidence',
    model VARCHAR(80) NOT NULL DEFAULT 'workspace-evidence',
    duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    INDEX idx_ai_ws (workspace_id, created_at),
    CONSTRAINT fk_ai_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_ai_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

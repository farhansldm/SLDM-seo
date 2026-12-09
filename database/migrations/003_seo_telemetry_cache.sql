SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS keyword_metrics_cache (
    cache_key CHAR(64) PRIMARY KEY,
    keyword_normalized VARCHAR(255) NOT NULL,
    location_code INT UNSIGNED NOT NULL,
    language_code VARCHAR(10) NOT NULL,
    search_volume INT UNSIGNED NOT NULL DEFAULT 0,
    cpc DECIMAL(10, 4) NOT NULL DEFAULT 0.0000,
    competition DECIMAL(5, 4) NULL,
    kd_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
    intent_label ENUM('informational', 'commercial', 'transactional', 'navigational') NOT NULL DEFAULT 'informational',
    monthly_trends_json JSON NULL,
    top_serp_snapshot_json JSON NULL,
    source_provider VARCHAR(32) NOT NULL DEFAULT 'dataforseo',
    fetched_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_kmc_expires (expires_at),
    INDEX idx_kmc_kw_loc (keyword_normalized, location_code, language_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gsc_page_query_snapshots (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    project_id CHAR(36) NOT NULL,
    snapshot_date DATE NOT NULL,
    page_url VARCHAR(2048) NOT NULL,
    page_url_hash CHAR(64) NOT NULL,
    query_text VARCHAR(512) NOT NULL,
    query_hash CHAR(64) NOT NULL,
    clicks INT UNSIGNED NOT NULL DEFAULT 0,
    impressions INT UNSIGNED NOT NULL DEFAULT 0,
    ctr DECIMAL(7, 6) NOT NULL DEFAULT 0.000000,
    avg_position DECIMAL(6, 2) NOT NULL DEFAULT 0.00,
    source VARCHAR(32) NOT NULL DEFAULT 'gsc_api',
    synced_at DATETIME NOT NULL,
    UNIQUE KEY uq_gsc_proj_date_pq (project_id, snapshot_date, page_url_hash, query_hash),
    INDEX idx_gsc_ws_proj_date (workspace_id, project_id, snapshot_date),
    INDEX idx_gsc_query (workspace_id, project_id, query_hash),
    CONSTRAINT fk_gsc_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_gsc_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

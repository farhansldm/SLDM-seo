SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS clients (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    company_name VARCHAR(150) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    retainer_amount DECIMAL(12,2) NULL,
    retainer_cycle VARCHAR(20) NOT NULL DEFAULT 'monthly',
    created_at DATETIME NOT NULL,
    INDEX idx_clients_workspace (workspace_id, status),
    CONSTRAINT fk_clients_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_contacts (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    client_id CHAR(36) NOT NULL,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    role_title VARCHAR(120) NULL,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    INDEX idx_contacts_client (workspace_id, client_id),
    CONSTRAINT fk_contacts_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_contacts_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_notes (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    client_id CHAR(36) NOT NULL,
    author_id CHAR(36) NULL,
    note TEXT NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_notes_client (workspace_id, client_id, created_at),
    CONSTRAINT fk_notes_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_notes_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_assignments (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    client_id CHAR(36) NOT NULL,
    user_id CHAR(36) NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_client_assignment (client_id, user_id),
    INDEX idx_assign_workspace (workspace_id, client_id),
    CONSTRAINT fk_assign_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    CONSTRAINT fk_assign_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
    CONSTRAINT fk_assign_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @client_sql := IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projects' AND COLUMN_NAME = 'client_id'),
    'SELECT 1',
    'ALTER TABLE projects ADD COLUMN client_id CHAR(36) NULL AFTER workspace_id, ADD INDEX idx_project_client (workspace_id, client_id)'
);
PREPARE client_stmt FROM @client_sql;
EXECUTE client_stmt;
DEALLOCATE PREPARE client_stmt;

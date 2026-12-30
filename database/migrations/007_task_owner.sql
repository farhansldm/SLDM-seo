SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Separate task Owner (accountable lead) from Assignee (person executing work).
-- Safe and idempotent to re-run on existing MySQL 8 / MariaDB 10.6+ databases.
SET @task_owner_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'tasks'
      AND COLUMN_NAME = 'owner_id'
);
SET @task_owner_sql := IF(
    @task_owner_exists = 0,
    'ALTER TABLE tasks ADD COLUMN owner_id CHAR(36) NULL AFTER assigned_to, ADD INDEX idx_tasks_owner (owner_id, status), ADD CONSTRAINT fk_task_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE task_owner_stmt FROM @task_owner_sql;
EXECUTE task_owner_stmt;
DEALLOCATE PREPARE task_owner_stmt;

-- Backfill existing tasks so Owner defaults to the original task creator without touching Assignee.
UPDATE tasks SET owner_id = created_by WHERE owner_id IS NULL AND created_by IS NOT NULL;

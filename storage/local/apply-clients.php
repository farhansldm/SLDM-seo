<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$dbPath = $root . '/storage/local/sldm-dev.sqlite';
$pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('clients', $tables, true)) {
    $pdo->exec("CREATE TABLE clients (
        id TEXT PRIMARY KEY,
        workspace_id TEXT NOT NULL,
        company_name TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'active',
        retainer_amount REAL NULL,
        retainer_cycle TEXT NOT NULL DEFAULT 'monthly',
        created_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE client_contacts (
        id TEXT PRIMARY KEY,
        workspace_id TEXT NOT NULL,
        client_id TEXT NOT NULL,
        name TEXT NOT NULL,
        email TEXT NOT NULL,
        role_title TEXT NULL,
        is_primary INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE client_notes (
        id TEXT PRIMARY KEY,
        workspace_id TEXT NOT NULL,
        client_id TEXT NOT NULL,
        author_id TEXT NULL,
        note TEXT NOT NULL,
        created_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE client_assignments (
        id TEXT PRIMARY KEY,
        workspace_id TEXT NOT NULL,
        client_id TEXT NOT NULL,
        user_id TEXT NOT NULL,
        created_at TEXT NOT NULL,
        UNIQUE (client_id, user_id)
    )");
}

$columns = array_column($pdo->query('PRAGMA table_info(projects)')->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('client_id', $columns, true)) {
    $pdo->exec('ALTER TABLE projects ADD COLUMN client_id TEXT NULL');
}

$now = gmdate('Y-m-d H:i:s');
$pdo->prepare('INSERT OR IGNORE INTO clients (id, workspace_id, company_name, status, retainer_amount, retainer_cycle, created_at) VALUES (?, ?, ?, ?, NULL, ?, ?)')
    ->execute(['00000000-0000-4000-8000-000000000201', '00000000-0000-4000-8000-000000000001', 'RR Car Wash Parramatta', 'active', 'monthly', $now]);
$pdo->exec("UPDATE projects SET client_id = '00000000-0000-4000-8000-000000000201' WHERE client_id IS NULL OR client_id = ''");
$pdo->exec("UPDATE audit_runs SET status = 'failed', error_message = 'Stale queued run cleared before retest' WHERE status = 'queued'");
$pdo->exec("UPDATE job_queue SET status = 'failed', last_error = 'Stale queued job cleared before retest' WHERE status IN ('pending', 'queued', 'processing')");

echo "clients ready\n";

<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app_core/bootstrap.php';

use App\Core\Database;
use App\Core\Logger;
use App\Core\Uuid;
use App\Crawler\BrowserRenderer;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use App\Queue\CrawlWorker;
use App\Queue\JobQueue;

$config = require dirname(__DIR__, 2) . '/app_core/config/env.php';
$pdo = Database::connect($config['db']);
$workspaceId = '00000000-0000-4000-8000-000000000001';
$projectId = '00000000-0000-4000-8000-000000000101';
$auditRunId = Uuid::v4();
$now = gmdate('Y-m-d H:i:s');
$pdo->prepare(
    'INSERT INTO audit_runs (id, workspace_id, project_id, status, health_score, total_pages, pages_crawled, issues_critical, issues_high, issues_medium, issues_low, issues_resolved, created_at)
     VALUES (:id, :workspace_id, :project_id, :status, NULL, 0, 0, 0, 0, 0, 0, 0, :created_at)'
)->execute([
    'id' => $auditRunId,
    'workspace_id' => $workspaceId,
    'project_id' => $projectId,
    'status' => 'queued',
    'created_at' => $now,
]);

$queue = new JobQueue($pdo, new Logger());
$job = $queue->enqueue($workspaceId, $projectId, 'crawl_audit', ['auditRunId' => $auditRunId, 'maxPages' => 10]);
$claimed = $queue->claimNext('retest-render');
if ($claimed === null) {
    fwrite(STDERR, "No job claimed\n");
    exit(1);
}
$worker = new CrawlWorker($pdo, $queue, new SafeHttpClient(), new DomAnalyzer(), new Logger(), new BrowserRenderer());
$result = $worker->handleJob($claimed);
$queue->markCompleted((string) $claimed['id'], 'Rendered crawl finished');
echo json_encode(['auditRunId' => $auditRunId, 'result' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;

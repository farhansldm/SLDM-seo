<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\WorkspaceContext;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Crawler\DomAnalyzer;
use App\Queue\JobQueue;
use PDO;

final class AuditRepository extends TenantRepository
{
    private JobQueue $queue;

    public function __construct(PDO $pdo, WorkspaceContext $context, ?JobQueue $queue = null)
    {
        parent::__construct($pdo, $context);
        $this->queue = $queue ?? new JobQueue($pdo);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRuns(?string $projectId = null): array
    {
        $sql = 'SELECT ar.id, ar.workspace_id, ar.project_id, ar.job_id, ar.status, ar.health_score,
                       ar.total_pages, ar.pages_crawled, ar.issues_critical, ar.issues_high,
                       ar.issues_medium, ar.issues_low, ar.issues_resolved, ar.diagnostics_json,
                       ar.error_message, ar.started_at, ar.completed_at, ar.created_at,
                       p.domain, p.name AS project_name,
                       jq.status AS job_status, jq.progress_pct, jq.progress_message, jq.attempts AS job_attempts
                FROM audit_runs ar
                INNER JOIN projects p ON p.id = ar.project_id AND p.workspace_id = ar.workspace_id
                LEFT JOIN job_queue jq ON jq.id = ar.job_id AND jq.workspace_id = ar.workspace_id
                WHERE ar.workspace_id = :workspace_id';

        $params = [];
        if ($projectId !== null && $projectId !== '') {
            $sql .= ' AND ar.project_id = :project_id';
            $params['project_id'] = $projectId;
        }
        $sql .= ' ORDER BY ar.created_at DESC';

        $rows = $this->fetchAllScoped($sql, $params);
        return array_map([$this, 'formatRunRow'], $rows);
    }

    /**
     * Enqueues a new crawl_audit job cleanly and creates the linked audit_runs record.
     *
     * @return array<string, mixed>
     */
    public function enqueueRun(string $projectId, int $maxPages = 25): array
    {
        $this->assertProjectInWorkspace($projectId);

        $auditRunId = Uuid::v4();
        $jobId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $job = $this->queue->enqueue(
                $this->workspaceId(),
                $projectId,
                'crawl_audit',
                [
                    'auditRunId' => $auditRunId,
                    'projectId' => $projectId,
                    'maxPages' => $maxPages,
                ],
                3,
                $jobId
            );

            $stmt = $this->pdo->prepare(
                'INSERT INTO audit_runs (
                    id, workspace_id, project_id, job_id, triggered_by, status,
                    total_pages, pages_crawled, created_at
                ) VALUES (
                    :id, :workspace_id, :project_id, :job_id, :triggered_by, :status,
                    0, 0, :created_at
                )'
            );
            $stmt->execute([
                'id' => $auditRunId,
                'workspace_id' => $this->workspaceId(),
                'project_id' => $projectId,
                'job_id' => $jobId,
                'triggered_by' => $this->userId(),
                'status' => 'queued',
                'created_at' => $now,
            ]);

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $detail = $this->getRunDetail($auditRunId, 1, 25);
        return [
            'queued' => true,
            'job' => $job,
            'crawlRun' => $detail['run'],
            'run' => $detail['run'],
            'summary' => $detail['summary'],
        ];
    }

    /**
     * Fetches workspace-scoped audit run detail, job progress, and paginated crawled pages.
     *
     * @return array<string, mixed>
     */
    public function getRunDetail(
        string $auditRunId,
        int $page = 1,
        int $limit = 25,
        string $severityFilter = 'all',
        string $repairFilter = 'all'
    ): array {
        $runRow = $this->fetchOneScoped(
            'SELECT ar.id, ar.workspace_id, ar.project_id, ar.job_id, ar.status, ar.health_score,
                    ar.total_pages, ar.pages_crawled, ar.issues_critical, ar.issues_high,
                    ar.issues_medium, ar.issues_low, ar.issues_resolved, ar.diagnostics_json,
                    ar.error_message, ar.started_at, ar.completed_at, ar.created_at,
                    p.domain, p.name AS project_name,
                    jq.status AS job_status, jq.progress_pct, jq.progress_message, jq.attempts AS job_attempts
             FROM audit_runs ar
             INNER JOIN projects p ON p.id = ar.project_id AND p.workspace_id = ar.workspace_id
             LEFT JOIN job_queue jq ON jq.id = ar.job_id AND jq.workspace_id = ar.workspace_id
             WHERE ar.id = :id AND ar.workspace_id = :workspace_id
             LIMIT 1',
            ['id' => $auditRunId]
        );
        if ($runRow === null) {
            throw new HttpException(404, 'audit_not_found', 'Audit run not found in workspace.');
        }

        $safeLimit = max(1, min(100, $limit));
        $safePage = max(1, $page);
        $offset = ($safePage - 1) * $safeLimit;

        $totalCountRow = $this->fetchOneScoped(
            'SELECT COUNT(*) AS cnt FROM crawled_pages WHERE audit_run_id = :run_id AND workspace_id = :workspace_id',
            ['run_id' => $auditRunId]
        );
        $totalCount = (int) ($totalCountRow['cnt'] ?? 0);

        $pageStmt = $this->pdo->prepare(
            'SELECT id, url, final_url, redirect_hops, status_code, title, title_pixel_width,
                    meta_description, meta_pixel_width, h1, headings_outline_json, canonical_url,
                    canonical_status, hreflang_json, robots_meta, is_indexable, is_client_rendered,
                    word_count, text_html_ratio, load_time_ms, depth, internal_links_count,
                    external_links_count, images_total, images_missing_alt, schema_types_json,
                    json_ld_errors_json, open_graph_complete, content_hash, issues_json,
                    resolved_issues_json, crawled_at
             FROM crawled_pages
             WHERE audit_run_id = :run_id AND workspace_id = :workspace_id
             ORDER BY depth ASC, url ASC
             LIMIT :limit OFFSET :offset'
        );
        $pageStmt->bindValue('run_id', $auditRunId, PDO::PARAM_STR);
        $pageStmt->bindValue('workspace_id', $this->workspaceId(), PDO::PARAM_STR);
        $pageStmt->bindValue('limit', $safeLimit, PDO::PARAM_INT);
        $pageStmt->bindValue('offset', $offset, PDO::PARAM_INT);
        $pageStmt->execute();
        $rawPages = $pageStmt->fetchAll();

        $formattedPages = array_map(
            fn (array $p): array => $this->formatPageRow($p, $severityFilter, $repairFilter),
            $rawPages
        );

        $run = $this->formatRunRow($runRow);
        $run['crawledUrls'] = $formattedPages;

        // Previous completed run delta comparison
        $comparison = null;
        $prevRow = $this->fetchOneScoped(
            "SELECT health_score, issues_critical, issues_high, issues_medium, issues_low
             FROM audit_runs
             WHERE workspace_id = :workspace_id
               AND project_id = :project_id
               AND status = 'completed'
               AND id <> :current_id
               AND created_at <= :created_at
             ORDER BY created_at DESC
             LIMIT 1",
            [
                'project_id' => $run['projectId'],
                'current_id' => $auditRunId,
                'created_at' => $run['createdAt'],
            ]
        );
        if ($prevRow !== null && $run['score'] !== null && $prevRow['health_score'] !== null) {
            $currTotal = $run['checks']['total'];
            $prevTotal = (int) $prevRow['issues_critical'] + (int) $prevRow['issues_high'] + (int) $prevRow['issues_medium'] + (int) $prevRow['issues_low'];
            $comparison = [
                'scoreDelta' => (int) $run['score'] - (int) $prevRow['health_score'],
                'issueDelta' => $currTotal - $prevTotal,
                'criticalDelta' => $run['checks']['critical'] - (int) $prevRow['issues_critical'],
            ];
        }

        return [
            'run' => $run,
            'crawlRun' => $run,
            'crawledUrls' => $formattedPages,
            'pages' => $formattedPages,
            'summary' => [
                'score' => $run['score'],
                'checks' => $run['checks'],
            ],
            'comparison' => $comparison,
            'job' => $run['job'],
            'pagination' => [
                'page' => $safePage,
                'limit' => $safeLimit,
                'totalItems' => $totalCount,
                'totalPages' => max(1, (int) ceil($totalCount / $safeLimit)),
            ],
        ];
    }

    /**
     * Marks/unmarks an issue inside a crawled page and deterministically recomputes audit_runs + project health score.
     *
     * @return array<string, mixed>
     */
    public function setIssueResolution(string $auditRunId, string $pageId, string $issueId, bool $resolved): array
    {
        $pageRow = $this->fetchOneScoped(
            'SELECT id, project_id, issues_json, resolved_issues_json
             FROM crawled_pages
             WHERE id = :page_id AND audit_run_id = :run_id AND workspace_id = :workspace_id
             LIMIT 1',
            ['page_id' => $pageId, 'run_id' => $auditRunId]
        );
        if ($pageRow === null) {
            throw new HttpException(404, 'page_not_found', 'Crawled page not found in this workspace audit.');
        }

        $issues = is_string($pageRow['issues_json'] ?? null) ? json_decode($pageRow['issues_json'], true) : [];
        $resolvedMap = is_string($pageRow['resolved_issues_json'] ?? null) ? json_decode($pageRow['resolved_issues_json'], true) : [];
        if (!is_array($resolvedMap)) {
            $resolvedMap = [];
        }

        $foundIssue = false;
        if (is_array($issues)) {
            foreach ($issues as $iss) {
                if (($iss['id'] ?? '') === $issueId) {
                    $foundIssue = true;
                    break;
                }
            }
        }
        if (!$foundIssue) {
            throw new HttpException(404, 'issue_not_found', 'Audit issue ID not found on this page.');
        }

        if ($resolved) {
            $resolvedMap[$issueId] = gmdate('Y-m-d H:i:s');
        } else {
            unset($resolvedMap[$issueId]);
        }

        $this->executeScoped(
            'UPDATE crawled_pages SET resolved_issues_json = :resolved WHERE id = :id AND workspace_id = :workspace_id',
            [
                'resolved' => json_encode($resolvedMap, JSON_UNESCAPED_SLASHES),
                'id' => $pageId,
            ]
        );

        // Recompute entire audit_run health_score and severity tallies deterministically
        $allPages = $this->fetchAllScoped(
            'SELECT issues_json, resolved_issues_json FROM crawled_pages WHERE audit_run_id = :run_id AND workspace_id = :workspace_id',
            ['run_id' => $auditRunId]
        );

        $effectiveIssues = [];
        $counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'resolved' => 0];
        foreach ($allPages as $p) {
            $pIssues = is_string($p['issues_json'] ?? null) ? json_decode($p['issues_json'], true) : [];
            $pResolved = is_string($p['resolved_issues_json'] ?? null) ? json_decode($p['resolved_issues_json'], true) : [];
            $resSet = is_array($pResolved) ? $pResolved : [];
            if (!is_array($pIssues)) {
                continue;
            }
            foreach ($pIssues as $iss) {
                $id = (string) ($iss['id'] ?? '');
                $sev = (string) ($iss['severity'] ?? 'low');
                $isResolved = $id !== '' && isset($resSet[$id]);
                if ($isResolved) {
                    $iss['status'] = 'resolved';
                    $counts['resolved']++;
                } elseif (isset($counts[$sev]) && ($iss['status'] ?? 'open') === 'open') {
                    $counts[$sev]++;
                }
                $effectiveIssues[] = $iss;
            }
        }

        $dom = new DomAnalyzer();
        $newScore = $dom->scoreFromIssues($effectiveIssues, count($allPages));

        $this->executeScoped(
            'UPDATE audit_runs
             SET health_score = :score,
                 issues_critical = :critical,
                 issues_high = :high,
                 issues_medium = :medium,
                 issues_low = :low,
                 issues_resolved = :resolved
             WHERE id = :id AND workspace_id = :workspace_id',
            [
                'score' => $newScore,
                'critical' => $counts['critical'],
                'high' => $counts['high'],
                'medium' => $counts['medium'],
                'low' => $counts['low'],
                'resolved' => $counts['resolved'],
                'id' => $auditRunId,
            ]
        );

        $latestRun = $this->fetchOneScoped(
            "SELECT id FROM audit_runs WHERE workspace_id = :workspace_id AND project_id = :project_id AND status = 'completed' ORDER BY created_at DESC LIMIT 1",
            ['project_id' => (string) $pageRow['project_id']]
        );
        if ($latestRun !== null && $latestRun['id'] === $auditRunId) {
            $this->executeScoped(
                'UPDATE projects SET seo_score = :score WHERE id = :project_id AND workspace_id = :workspace_id',
                ['score' => $newScore, 'project_id' => (string) $pageRow['project_id']]
            );
        }

        return $this->getRunDetail($auditRunId);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRunRow(array $row): array
    {
        $diag = is_string($row['diagnostics_json'] ?? null) ? json_decode($row['diagnostics_json'], true) : null;
        $critical = (int) ($row['issues_critical'] ?? 0);
        $high = (int) ($row['issues_high'] ?? 0);
        $medium = (int) ($row['issues_medium'] ?? 0);
        $low = (int) ($row['issues_low'] ?? 0);
        $resolved = (int) ($row['issues_resolved'] ?? 0);
        $score = $row['health_score'] !== null ? (int) $row['health_score'] : null;

        return [
            'id' => (string) $row['id'],
            'workspaceId' => (string) $row['workspace_id'],
            'projectId' => (string) $row['project_id'],
            'domain' => (string) ($row['domain'] ?? ''),
            'projectName' => (string) ($row['project_name'] ?? ''),
            'jobId' => $row['job_id'] !== null ? (string) $row['job_id'] : null,
            'status' => (string) $row['status'],
            'source' => 'live',
            'score' => $score,
            'healthScore' => $score,
            'totalUrls' => (int) ($row['total_pages'] ?? 0),
            'totalPages' => (int) ($row['total_pages'] ?? 0),
            'pagesCrawled' => (int) ($row['pages_crawled'] ?? 0),
            'checks' => [
                'total' => $critical + $high + $medium + $low,
                'critical' => $critical,
                'high' => $high,
                'medium' => $medium,
                'low' => $low,
                'resolved' => $resolved,
            ],
            'diagnostics' => is_array($diag) ? $diag : null,
            'errorMessage' => $row['error_message'] !== null ? (string) $row['error_message'] : null,
            'startedAt' => $row['started_at'] !== null ? (string) $row['started_at'] : null,
            'completedAt' => $row['completed_at'] !== null ? (string) $row['completed_at'] : null,
            'createdAt' => (string) $row['created_at'],
            'job' => $row['job_id'] !== null ? [
                'id' => (string) $row['job_id'],
                'status' => (string) ($row['job_status'] ?? 'pending'),
                'progressPct' => (int) ($row['progress_pct'] ?? 0),
                'progressMessage' => (string) ($row['progress_message'] ?? ''),
                'attempts' => (int) ($row['job_attempts'] ?? 0),
            ] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatPageRow(array $row, string $severityFilter, string $repairFilter): array
    {
        $issues = is_string($row['issues_json'] ?? null) ? json_decode($row['issues_json'], true) : [];
        $resolvedMap = is_string($row['resolved_issues_json'] ?? null) ? json_decode($row['resolved_issues_json'], true) : [];
        $resolvedIds = is_array($resolvedMap) ? $resolvedMap : [];
        $headings = is_string($row['headings_outline_json'] ?? null) ? json_decode($row['headings_outline_json'], true) : [];
        $hreflang = is_string($row['hreflang_json'] ?? null) ? json_decode($row['hreflang_json'], true) : [];
        $schemaTypes = is_string($row['schema_types_json'] ?? null) ? json_decode($row['schema_types_json'], true) : [];
        $jsonLdErrors = is_string($row['json_ld_errors_json'] ?? null) ? json_decode($row['json_ld_errors_json'], true) : [];

        $hydratedChecks = [];
        if (is_array($issues)) {
            foreach ($issues as $iss) {
                $issId = (string) ($iss['id'] ?? '');
                $isResolved = $issId !== '' && isset($resolvedIds[$issId]);
                $status = $isResolved ? 'resolved' : (string) ($iss['status'] ?? 'open');
                $sev = (string) ($iss['severity'] ?? 'low');

                if ($severityFilter !== 'all' && $sev !== $severityFilter) {
                    continue;
                }
                $isPassing = $status === 'pass' || $sev === 'info';
                if ($repairFilter === 'open' && ($isResolved || $isPassing)) {
                    continue;
                }
                if ($repairFilter === 'resolved' && !$isResolved) {
                    continue;
                }

                $iss['status'] = $status;
                $iss['pageId'] = (string) $row['id'];
                $hydratedChecks[] = $iss;
            }
        }

        return [
            'id' => (string) $row['id'],
            'url' => (string) $row['url'],
            'finalUrl' => $row['final_url'] !== null ? (string) $row['final_url'] : (string) $row['url'],
            'redirectHops' => (int) ($row['redirect_hops'] ?? 0),
            'statusCode' => (int) ($row['status_code'] ?? 0),
            'title' => $row['title'] !== null ? (string) $row['title'] : null,
            'titlePixelWidth' => (int) ($row['title_pixel_width'] ?? 0),
            'metaDescription' => $row['meta_description'] !== null ? (string) $row['meta_description'] : null,
            'metaPixelWidth' => (int) ($row['meta_pixel_width'] ?? 0),
            'h1' => $row['h1'] !== null ? (string) $row['h1'] : null,
            'headingsOutline' => is_array($headings) ? $headings : [],
            'canonicalUrl' => $row['canonical_url'] !== null ? (string) $row['canonical_url'] : null,
            'canonicalStatus' => (string) ($row['canonical_status'] ?? 'missing'),
            'hreflang' => is_array($hreflang) ? $hreflang : [],
            'robotsMeta' => $row['robots_meta'] !== null ? (string) $row['robots_meta'] : null,
            'isIndexable' => (int) ($row['is_indexable'] ?? 1) === 1,
            'isClientRendered' => (int) ($row['is_client_rendered'] ?? 0) === 1,
            'wordCount' => (int) ($row['word_count'] ?? 0),
            'textHtmlRatio' => (float) ($row['text_html_ratio'] ?? 0),
            'loadTimeMs' => (int) ($row['load_time_ms'] ?? 0),
            'depth' => (int) ($row['depth'] ?? 0),
            'internalLinksCount' => (int) ($row['internal_links_count'] ?? 0),
            'externalLinksCount' => (int) ($row['external_links_count'] ?? 0),
            'imagesTotal' => (int) ($row['images_total'] ?? 0),
            'imagesMissingAlt' => (int) ($row['images_missing_alt'] ?? 0),
            'schemaTypes' => is_array($schemaTypes) ? $schemaTypes : [],
            'jsonLdErrors' => is_array($jsonLdErrors) ? $jsonLdErrors : [],
            'openGraphComplete' => (int) ($row['open_graph_complete'] ?? 0) === 1,
            'contentHash' => (string) ($row['content_hash'] ?? ''),
            'signals' => [
                'isClientRendered' => (int) ($row['is_client_rendered'] ?? 0) === 1,
            ],
            'checks' => $hydratedChecks,
            'crawledAt' => (string) $row['crawled_at'],
        ];
    }
}

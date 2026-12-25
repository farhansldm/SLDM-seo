<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\WorkspaceContext;
use App\Contracts\TelemetryContract;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\Queue\JobQueue;
use App\Repositories\ProjectRepository;
use App\Crawler\BrowserRenderer;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use App\Telemetry\DataForSeoClient;
use App\Telemetry\PsiClient;
use App\Telemetry\SerpGapAnalyzer;
use App\Telemetry\SiteKeywordIdeas;
use PDO;

final class TelemetryController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly DataForSeoClient $dataForSeo,
        private readonly PsiClient $psiClient,
        private readonly SerpGapAnalyzer $gapAnalyzer,
        private readonly ?SiteKeywordIdeas $siteKeywordIdeas = null,
    ) {
    }

    /**
     * POST /api/keywords/research
     */
    public function researchKeywords(Request $request, array $params, mixed $context): Response
    {
        $this->requireContext($context);
        $input = TelemetryContract::validateKeywordResearch($request->body());

        $data = $this->dataForSeo->researchKeywords(
            $input['keywords'],
            $input['locationCode'],
            $input['languageCode'],
            $input['includeLiveSerp']
        );

        return Response::ok($data);
    }

    /**
     * POST /api/keywords/ideas
     */
    public function keywordIdeas(Request $request, array $params, mixed $context): Response
    {
        $this->requireContext($context);
        $input = TelemetryContract::validateKeywordIdeas($request->body());

        try {
            $data = $this->dataForSeo->getKeywordIdeas(
                $input['seed'],
                $input['locationCode'],
                $input['languageCode'],
                $input['limit']
            );
        } catch (HttpException $exception) {
            if ($exception->status() !== 503 || $input['websiteId'] === null) {
                throw $exception;
            }
            $ctx = $this->requireContext($context);
            $ideas = $this->siteKeywordIdeas ?? new SiteKeywordIdeas($this->pdo, new SafeHttpClient(), new DomAnalyzer(), new BrowserRenderer(new SafeHttpClient()));
            $data = $ideas->suggest(
                $ctx->workspaceId,
                $input['websiteId'],
                $input['seed'],
                $input['locationCode'],
                $input['languageCode'],
                $input['limit']
            );
        }

        return Response::ok($data);
    }

    /**
     * POST /api/serp/gap-analysis
     */
    public function gapAnalysis(Request $request, array $params, mixed $context): Response
    {
        $this->requireContext($context);
        $input = TelemetryContract::validateGapAnalysis($request->body());

        $result = $this->gapAnalyzer->analyze(
            $input['keyword'],
            $input['locationCode'],
            $input['languageCode'],
            $input['targetUrl'],
            $input['competitorUrls']
        );

        return Response::ok($result);
    }

    /**
     * POST /api/psi/analyze
     */
    public function psiAnalyze(Request $request, array $params, mixed $context): Response
    {
        $this->requireContext($context);
        $input = TelemetryContract::validatePsiAnalyze($request->body());

        return Response::ok($this->psiClient->analyzeUrl($input['url'], $input['strategies']));
    }

    /**
     * POST /api/projects/{projectId}/gsc-sync
     * Enqueues a CloudLinux-safe asynchronous GSC analytics sync job.
     *
     * @param array<string, string> $params
     */
    public function queueGscSync(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->requireContext($context);
        $input = TelemetryContract::validateGscSync((string) ($params['projectId'] ?? ''), $request->body());

        // Mandatory tenant ownership verification before queuing job
        $projectRepo = new ProjectRepository($this->pdo, $ctx);
        $project = $projectRepo->findOrFail($input['projectId']);

        $queue = new JobQueue($this->pdo);
        $job = $queue->enqueue(
            $ctx->workspaceId,
            $input['projectId'],
            'gsc_sync',
            [
                'projectId' => $input['projectId'],
                'domain' => $project['domain'],
                'startDate' => $input['startDate'],
                'endDate' => $input['endDate'],
            ],
            3
        );

        return Response::ok([
            'queued' => true,
            'projectId' => $input['projectId'],
            'startDate' => $input['startDate'],
            'endDate' => $input['endDate'],
            'job' => $job,
        ], 202);
    }

    /**
     * GET /api/projects/{projectId}/gsc-snapshots
     *
     * @param array<string, string> $params
     */
    public function listGscSnapshots(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->requireContext($context);
        $projectId = (string) ($params['projectId'] ?? '');
        if (!Uuid::isValid($projectId)) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }

        $projectRepo = new ProjectRepository($this->pdo, $ctx);
        $projectRepo->findOrFail($projectId);

        $limit = max(1, min(1000, (int) $request->query('limit', 50)));
        $stmt = $this->pdo->prepare(
            'SELECT id, snapshot_date, page_url, query_text, clicks, impressions, ctr, avg_position, source, synced_at
             FROM gsc_page_query_snapshots
             WHERE workspace_id = :workspace_id AND project_id = :project_id
             ORDER BY snapshot_date DESC, clicks DESC, impressions DESC
             LIMIT :limit'
        );
        $stmt->bindValue('workspace_id', $ctx->workspaceId, PDO::PARAM_STR);
        $stmt->bindValue('project_id', $projectId, PDO::PARAM_STR);
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $rows = array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'snapshotDate' => (string) $r['snapshot_date'],
            'pageUrl' => (string) $r['page_url'],
            'queryText' => (string) $r['query_text'],
            'clicks' => (int) $r['clicks'],
            'impressions' => (int) $r['impressions'],
            'ctr' => round((float) $r['ctr'], 6),
            'avgPosition' => round((float) $r['avg_position'], 2),
            'source' => (string) $r['source'],
            'syncedAt' => (string) $r['synced_at'],
        ], $stmt->fetchAll());

        return Response::ok(['snapshots' => $rows]);
    }

    private function requireContext(mixed $context): WorkspaceContext
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }
        return $context;
    }
}

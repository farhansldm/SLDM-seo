<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\WorkspaceContext;
use App\Core\Crypto;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\Delivery\DeliveryRepository;
use PDO;

final class DeliveryController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?Crypto $crypto = null,
    ) {
    }

    public function keywordDashboard(Request $request, array $params, mixed $context): Response
    {
        $filters = [];
        foreach (['q', 'intent', 'device', 'location', 'movement'] as $key) {
            $filters[$key] = (string) $request->query($key, '');
        }

        return Response::ok($this->repo($context)->keywordDashboard($this->projectId($params), $filters));
    }

    public function createKeyword(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->createKeyword($this->projectId($params), $request->body()), 201);
    }

    public function updateKeyword(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->updateKeyword($this->idParam($params, 'keywordId'), $request->body()));
    }

    public function deleteKeyword(Request $request, array $params, mixed $context): Response
    {
        $this->repo($context)->deleteKeyword($this->idParam($params, 'keywordId'));

        return Response::ok(['deleted' => true]);
    }

    public function createGroup(Request $request, array $params, mixed $context): Response
    {
        $name = (string) ($request->body()['name'] ?? '');

        return Response::ok($this->repo($context)->createGroup($this->projectId($params), $name), 201);
    }

    public function importKeywords(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->importKeywords($this->projectId($params), $this->csv($request)));
    }

    public function importRankings(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->importRankings($this->projectId($params), $this->csv($request)));
    }

    public function sampleRankings(Request $request, array $params, mixed $context): Response
    {
        $days = (int) ($request->body()['days'] ?? 30);

        return Response::ok($this->repo($context)->sampleRankings($this->projectId($params), $days));
    }

    public function exportKeywords(Request $request, array $params, mixed $context): Response
    {
        $filters = [];
        foreach (['q', 'intent', 'device', 'location'] as $key) {
            $filters[$key] = (string) $request->query($key, '');
        }
        $csv = $this->repo($context)->exportKeywords($this->projectId($params), $filters);

        return Response::download($csv, 'text/csv; charset=utf-8', 'tracked-keywords.csv');
    }

    public function seoDashboard(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->seoDashboard($this->projectId($params)));
    }

    public function importMetrics(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->importMetrics($this->projectId($params), $this->csv($request)));
    }

    public function importBacklinks(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->importBacklinks($this->projectId($params), $this->csv($request)));
    }

    public function createCompetitor(Request $request, array $params, mixed $context): Response
    {
        $body = $request->body();

        return Response::ok($this->repo($context)->createCompetitor(
            $this->projectId($params),
            (string) ($body['name'] ?? $body['domain'] ?? ''),
            (string) ($body['domain'] ?? ''),
            (string) ($body['priority'] ?? 'medium')
        ), 201);
    }

    public function updateCompetitor(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->updateCompetitor($this->idParam($params, 'competitorId'), $request->body()));
    }

    public function deleteCompetitor(Request $request, array $params, mixed $context): Response
    {
        $competitorId = $this->idParam($params, 'competitorId');
        $this->repo($context)->deleteCompetitor($competitorId);
        return Response::ok(['deleted' => true, 'id' => $competitorId]);
    }

    public function importCompetitorKeywords(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->importCompetitorKeywords($this->idParam($params, 'competitorId'), $this->csv($request)));
    }

    public function listTasks(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->listTasks(false));
    }

    public function myTasks(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->listTasks(true));
    }

    public function showTask(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->showTask($this->idParam($params, 'taskId')));
    }

    public function createTask(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->createTask($request->body()), 201);
    }

    public function updateTask(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->updateTask($this->idParam($params, 'taskId'), $request->body()));
    }

    public function deleteTask(Request $request, array $params, mixed $context): Response
    {
        $this->repo($context)->deleteTask($this->idParam($params, 'taskId'));

        return Response::ok(['deleted' => true]);
    }

    public function addComment(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->addComment($this->idParam($params, 'taskId'), (string) ($request->body()['comment'] ?? '')), 201);
    }

    public function addAttachment(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->addAttachment($this->idParam($params, 'taskId'), (string) ($request->body()['fileUrl'] ?? '')), 201);
    }

    public function workload(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->workload());
    }

    public function notifications(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->notifications());
    }

    public function readNotification(Request $request, array $params, mixed $context): Response
    {
        $this->repo($context)->readNotification($this->idParam($params, 'notificationId'));

        return Response::ok(['read' => true]);
    }

    public function alerts(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->alerts((string) $request->query('status', 'open')));
    }

    public function resolveAlert(Request $request, array $params, mixed $context): Response
    {
        $this->repo($context)->resolveAlert($this->idParam($params, 'alertId'));

        return Response::ok(['resolved' => true]);
    }

    public function listReports(Request $request, array $params, mixed $context): Response
    {
        $clientId = trim((string) $request->query('clientId', ''));
        return Response::ok($this->repo($context)->listReports($clientId !== '' ? $clientId : null));
    }

    public function showReport(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->showReport($this->idParam($params, 'reportId')));
    }

    public function createReport(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->createReport($request->body()), 201);
    }

    public function approveReport(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->approveReport($this->idParam($params, 'reportId')));
    }

    public function generateReportPdf(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->generateReportPdf($this->idParam($params, 'reportId')));
    }

    public function downloadReportPdf(Request $request, array $params, mixed $context): Response
    {
        $pdf = $this->repo($context)->reportPdf($this->idParam($params, 'reportId'));

        return Response::download($pdf, 'application/pdf', 'seo-report.pdf');
    }

    public function aiWorkflows(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->aiWorkflows());
    }

    public function aiHistory(Request $request, array $params, mixed $context): Response
    {
        $clientId = trim((string) $request->query('clientId', ''));
        $websiteId = trim((string) ($request->query('websiteId', '') ?: $request->query('projectId', '')));
        return Response::ok($this->repo($context)->aiHistory(
            $clientId !== '' ? $clientId : null,
            $websiteId !== '' ? $websiteId : null
        ));
    }

    public function aiGenerate(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->generateDraft($request->body()), 201);
    }

    public function aiReview(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->reviewDraft(
            $this->idParam($params, 'requestId'),
            (string) ($request->body()['reviewStatus'] ?? '')
        ));
    }

    public function rotateShareToken(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->rotateShareToken($this->projectId($params)));
    }

    public function revokeShareToken(Request $request, array $params, mixed $context): Response
    {
        $this->repo($context)->revokeShareToken($this->projectId($params));

        return Response::ok(['revoked' => true]);
    }

    public function connectGsc(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->connectGsc($this->projectId($params), $request->body()));
    }

    public function disconnectGsc(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->disconnectGsc($this->projectId($params)));
    }

    private function repo(mixed $context): DeliveryRepository
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }

        return new DeliveryRepository($this->pdo, $context, $this->crypto);
    }

    /**
     * @param array<string, string> $params
     */
    private function projectId(array $params): string
    {
        $projectId = (string) ($params['projectId'] ?? '');
        if (!Uuid::isValid($projectId)) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }

        return $projectId;
    }

    /**
     * @param array<string, string> $params
     */
    private function idParam(array $params, string $key): string
    {
        $id = (string) ($params[$key] ?? '');
        if (!Uuid::isValid($id)) {
            throw new HttpException(404, 'not_found', 'Record not found.');
        }

        return $id;
    }

    private function csv(Request $request): string
    {
        $csv = (string) ($request->body()['csv'] ?? '');
        if (trim($csv) === '') {
            throw new HttpException(422, 'validation_error', 'CSV data is required.');
        }

        return $csv;
    }
}

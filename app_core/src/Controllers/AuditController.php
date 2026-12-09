<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\WorkspaceContext;
use App\Contracts\AuditContract;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\Crawler\ExportService;
use App\Repositories\AuditRepository;
use PDO;

final class AuditController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?string $exportsRoot = null,
    ) {
    }

    /**
     * GET /api/audits?projectId=... (or GET /api/websites/{projectId}/audits)
     *
     * @param array<string, string> $params
     */
    public function list(Request $request, array $params, mixed $context): Response
    {
        $projectId = trim((string) ($params['projectId'] ?? $request->query('projectId', $request->query('websiteId', ''))));
        if ($projectId !== '' && !Uuid::isValid($projectId)) {
            throw new HttpException(422, 'validation_error', 'Invalid projectId filter.');
        }

        $repo = $this->repo($context);
        return Response::ok(['runs' => $repo->listRuns($projectId !== '' ? $projectId : null)]);
    }

    /**
     * POST /api/audits (or POST /api/websites/{projectId}/audits/run)
     *
     * @param array<string, string> $params
     */
    public function trigger(Request $request, array $params, mixed $context): Response
    {
        $routeProjectId = isset($params['projectId']) && $params['projectId'] !== '' ? $params['projectId'] : null;
        $input = AuditContract::validateTrigger($request->body(), $routeProjectId);

        $repo = $this->repo($context);
        return Response::ok($repo->enqueueRun($input['projectId'], $input['maxPages']), 202);
    }

    /**
     * GET /api/audits/{auditRunId}?page=1&limit=25&severity=all&repairStatus=all
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params, mixed $context): Response
    {
        $auditRunId = (string) ($params['auditRunId'] ?? '');
        if (!Uuid::isValid($auditRunId)) {
            throw new HttpException(404, 'audit_not_found', 'Audit run not found.');
        }

        $page = max(1, (int) $request->query('page', 1));
        $limit = max(1, min(100, (int) $request->query('limit', 25)));
        $severity = (string) $request->query('severity', 'all');
        $repairStatus = (string) $request->query('repairStatus', 'all');

        $repo = $this->repo($context);
        return Response::ok($repo->getRunDetail($auditRunId, $page, $limit, $severity, $repairStatus));
    }

    /**
     * PATCH /api/audits/{auditRunId}/issues/resolve
     *
     * @param array<string, string> $params
     */
    public function resolveIssue(Request $request, array $params, mixed $context): Response
    {
        $auditRunId = (string) ($params['auditRunId'] ?? '');
        if (!Uuid::isValid($auditRunId)) {
            throw new HttpException(404, 'audit_not_found', 'Audit run not found.');
        }

        $input = AuditContract::validateResolveIssue($request->body());
        $repo = $this->repo($context);
        return Response::ok($repo->setIssueResolution($auditRunId, $input['pageId'], $input['issueId'], $input['resolved']));
    }

    /**
     * POST /api/audits/{auditRunId}/export
     *
     * @param array<string, string> $params
     */
    public function createExport(Request $request, array $params, mixed $context): Response
    {
        $auditRunId = (string) ($params['auditRunId'] ?? '');
        if (!Uuid::isValid($auditRunId)) {
            throw new HttpException(404, 'audit_not_found', 'Audit run not found.');
        }

        $payload = $request->body();
        if (!isset($payload['format']) && $request->query('format') !== null) {
            $payload['format'] = (string) $request->query('format');
        }
        $input = AuditContract::validateExport($payload);

        $exportService = $this->exportService($context);
        $export = $exportService->generateAuditExport($auditRunId, $input['format']);

        return Response::ok(['export' => $export], 201);
    }

    /**
     * GET /api/audits/{auditRunId}/export?format=csv (generates & streams immediately)
     *
     * @param array<string, string> $params
     */
    public function streamAuditExport(Request $request, array $params, mixed $context): Response
    {
        $auditRunId = (string) ($params['auditRunId'] ?? '');
        if (!Uuid::isValid($auditRunId)) {
            throw new HttpException(404, 'audit_not_found', 'Audit run not found.');
        }

        $input = AuditContract::validateExport(['format' => (string) $request->query('format', 'csv')]);
        $exportService = $this->exportService($context);
        $meta = $exportService->generateAuditExport($auditRunId, $input['format']);
        return $exportService->streamExport((string) $meta['id']);
    }

    /**
     * GET /api/exports/{exportId}
     *
     * @param array<string, string> $params
     */
    public function downloadExport(Request $request, array $params, mixed $context): Response
    {
        $exportId = (string) ($params['exportId'] ?? '');
        if (!Uuid::isValid($exportId)) {
            throw new HttpException(404, 'export_not_found', 'Export not found.');
        }

        return $this->exportService($context)->streamExport($exportId);
    }

    private function repo(mixed $context): AuditRepository
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }
        return new AuditRepository($this->pdo, $context);
    }

    private function exportService(mixed $context): ExportService
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }
        return new ExportService($this->pdo, $context, $this->exportsRoot);
    }
}

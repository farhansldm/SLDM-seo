<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\WorkspaceContext;
use App\Contracts\ProjectContract;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\Repositories\ProjectRepository;
use PDO;

final class ProjectController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function list(Request $request, array $params, mixed $context): Response
    {
        $repo = $this->repo($context);
        return Response::ok(['projects' => $repo->listAll()]);
    }

    /**
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params, mixed $context): Response
    {
        $projectId = (string) ($params['projectId'] ?? '');
        if (!Uuid::isValid($projectId)) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }
        $repo = $this->repo($context);
        return Response::ok(['project' => $repo->findOrFail($projectId)]);
    }

    public function create(Request $request, array $params, mixed $context): Response
    {
        $input = ProjectContract::validateCreate($request->body());
        $repo = $this->repo($context);
        return Response::ok(['project' => $repo->create($input)], 201);
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params, mixed $context): Response
    {
        $projectId = (string) ($params['projectId'] ?? '');
        if (!Uuid::isValid($projectId)) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }
        $input = ProjectContract::validateUpdate($request->body());
        $repo = $this->repo($context);
        return Response::ok(['project' => $repo->update($projectId, $input)]);
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params, mixed $context): Response
    {
        $projectId = (string) ($params['projectId'] ?? '');
        if (!Uuid::isValid($projectId)) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }
        $repo = $this->repo($context);
        $repo->delete($projectId);
        return Response::ok(['deleted' => true, 'id' => $projectId]);
    }

    private function repo(mixed $context): ProjectRepository
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }
        return new ProjectRepository($this->pdo, $context);
    }
}

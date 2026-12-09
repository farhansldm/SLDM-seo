<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\WorkspaceContext;
use App\Core\HttpException;
use PDO;

abstract class TenantRepository
{
    public function __construct(
        protected readonly PDO $pdo,
        protected readonly WorkspaceContext $context,
    ) {
    }

    public function workspaceId(): string
    {
        return $this->context->workspaceId;
    }

    public function userId(): string
    {
        return $this->context->userId;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    protected function fetchAllScoped(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $params['workspace_id'] = $this->context->workspaceId;
        $stmt->execute($params);
        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    protected function fetchOneScoped(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $params['workspace_id'] = $this->context->workspaceId;
        $stmt->execute($params);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function executeScoped(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $params['workspace_id'] = $this->context->workspaceId;
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    protected function assertProjectInWorkspace(string $projectId): void
    {
        $row = $this->fetchOneScoped(
            'SELECT id FROM projects WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
            ['id' => $projectId]
        );
        if ($row === null) {
            throw new HttpException(404, 'project_not_found', 'Project not found in active workspace.');
        }
    }
}

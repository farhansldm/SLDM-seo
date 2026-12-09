<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\HttpException;
use App\Core\Request;
use PDO;

final class RbacMiddleware
{
    private const ROLE_PERMISSIONS = [
        'admin' => [
            'projects:read',
            'projects:write',
            'projects:delete',
            'team:read',
            'team:manage',
            'audits:run',
            'keywords:research',
            'agent:generate',
            'agent:approve',
            'rules:approve_global',
        ],
        'seo_lead' => [
            'projects:read',
            'projects:write',
            'projects:delete',
            'team:read',
            'audits:run',
            'keywords:research',
            'agent:generate',
            'agent:approve',
            'rules:approve_global',
        ],
        'analyst' => [
            'projects:read',
            'audits:run',
            'keywords:research',
            'agent:generate',
            'agent:approve',
        ],
        'content_writer' => [
            'projects:read',
            'keywords:research',
            'agent:generate',
        ],
    ];

    public function __construct(
        private readonly JwtService $jwt,
        private readonly PDO $pdo,
    ) {
    }

    public function authenticate(): callable
    {
        return function (Request $request): WorkspaceContext {
            $token = $request->bearerToken();
            if ($token === null || $token === '') {
                throw new HttpException(401, 'unauthorized', 'Missing bearer access token.');
            }

            $claims = $this->jwt->verify($token);

            $stmt = $this->pdo->prepare(
                'SELECT u.id, u.email, u.full_name, u.is_active, wm.workspace_id, wm.role
                 FROM users u
                 INNER JOIN workspace_members wm ON wm.user_id = u.id
                 WHERE u.id = :user_id AND wm.workspace_id = :workspace_id
                 LIMIT 1'
            );
            $stmt->execute([
                'user_id' => $claims['sub'],
                'workspace_id' => $claims['wid'],
            ]);
            $row = $stmt->fetch();

            if (!is_array($row) || (int) $row['is_active'] !== 1) {
                throw new HttpException(401, 'account_inactive', 'Account is disabled or no longer has workspace access.');
            }

            return new WorkspaceContext(
                (string) $row['id'],
                (string) $row['workspace_id'],
                (string) $row['role'],
                (string) $row['email'],
                (string) $row['full_name']
            );
        };
    }

    /**
     * @param list<string> $allowedRoles
     */
    public function requireRoles(array $allowedRoles): callable
    {
        return static function (Request $request, array $params, mixed $context) use ($allowedRoles): WorkspaceContext {
            if (!$context instanceof WorkspaceContext) {
                throw new HttpException(401, 'unauthorized', 'Authentication required.');
            }
            if (!in_array($context->role, $allowedRoles, true)) {
                throw new HttpException(403, 'forbidden', 'Your workspace role cannot perform this action.');
            }
            return $context;
        };
    }

    public function requirePermission(string $permission): callable
    {
        return static function (Request $request, array $params, mixed $context) use ($permission): WorkspaceContext {
            if (!$context instanceof WorkspaceContext) {
                throw new HttpException(401, 'unauthorized', 'Authentication required.');
            }
            $grants = self::ROLE_PERMISSIONS[$context->role] ?? [];
            if (!in_array($permission, $grants, true)) {
                throw new HttpException(403, 'forbidden', "Missing required permission: {$permission}.");
            }
            return $context;
        };
    }

    public static function hasPermission(string $role, string $permission): bool
    {
        return in_array($permission, self::ROLE_PERMISSIONS[$role] ?? [], true);
    }
}

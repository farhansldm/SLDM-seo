<?php

declare(strict_types=1);

namespace App\Auth;

use App\Contracts\AuthContract;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use PDO;

final class AuthController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly JwtService $jwt,
        private readonly SessionService $sessions,
        private readonly RateLimiter $rateLimiter,
        private readonly Logger $logger,
        private readonly bool $cookieSecure = true,
    ) {
    }

    public function login(Request $request): Response
    {
        $input = AuthContract::validateLogin($request->body());
        $rateKey = 'login:' . $request->ip() . ':' . $input['email'];

        $this->rateLimiter->assertAllowed($rateKey);

        $stmt = $this->pdo->prepare(
            'SELECT id, email, password_hash, full_name, is_active
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $stmt->execute(['email' => $input['email']]);
        $user = $stmt->fetch();

        if (!is_array($user) || !password_verify($input['password'], (string) $user['password_hash'])) {
            $attempts = $this->rateLimiter->recordFailure($rateKey);
            $this->logger->warning('Failed login attempt', [
                'email' => $input['email'],
                'ip' => $request->ip(),
                'attempts' => $attempts,
            ]);
            throw new HttpException(401, 'invalid_credentials', 'Invalid email or password.');
        }

        if ((int) $user['is_active'] !== 1) {
            throw new HttpException(403, 'account_disabled', 'Your account is deactivated. Contact your workspace administrator.');
        }

        $memberships = $this->fetchUserWorkspaces((string) $user['id']);
        if ($memberships === []) {
            throw new HttpException(403, 'no_workspace', 'No active workspace membership found for this account.');
        }

        $active = $memberships[0];
        if ($input['workspaceId'] !== null) {
            $matched = null;
            foreach ($memberships as $m) {
                if ($m['workspace']['id'] === $input['workspaceId']) {
                    $matched = $m;
                    break;
                }
            }
            if ($matched === null) {
                throw new HttpException(403, 'forbidden', 'You do not belong to the requested workspace.');
            }
            $active = $matched;
        }

        $this->rateLimiter->clear($rateKey);
        $now = gmdate('Y-m-d H:i:s');
        $up = $this->pdo->prepare('UPDATE users SET last_login_at = :now WHERE id = :id');
        $up->execute(['now' => $now, 'id' => $user['id']]);

        $ctx = new WorkspaceContext(
            (string) $user['id'],
            (string) $active['workspace']['id'],
            (string) $active['role'],
            (string) $user['email'],
            (string) $user['full_name']
        );

        $accessToken = $this->jwt->issue($ctx);
        $refresh = $this->sessions->issue($ctx->userId, $ctx->workspaceId, $request->ip(), $request->userAgent());

        return Response::ok([
            'accessToken' => $accessToken,
            'expiresIn' => $this->jwt->ttlSeconds(),
            'user' => [
                'id' => $ctx->userId,
                'email' => $ctx->email,
                'fullName' => $ctx->fullName,
                'role' => $ctx->role,
                'workspaceId' => $ctx->workspaceId,
            ],
            'workspace' => $active['workspace'],
            'workspaces' => array_map(static fn (array $m): array => $m['workspace'] + ['role' => $m['role']], $memberships),
        ])->withCookie(
            SessionService::COOKIE_NAME,
            $refresh['rawToken'],
            $refresh['expiresAtTs'],
            '/api/auth',
            $this->cookieSecure,
            true,
            'Strict'
        );
    }

    public function refresh(Request $request): Response
    {
        $rawCookie = $request->cookie(SessionService::COOKIE_NAME);
        if ($rawCookie === null || $rawCookie === '') {
            throw new HttpException(401, 'missing_refresh_token', 'Refresh cookie was not provided.');
        }

        $rotated = $this->sessions->rotate($rawCookie, $request->ip(), $request->userAgent());
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.email, u.full_name, u.is_active, wm.role,
                    w.id AS workspace_id, w.name AS workspace_name, w.default_country_code, w.default_location_code
             FROM users u
             INNER JOIN workspace_members wm ON wm.user_id = u.id
             INNER JOIN workspaces w ON w.id = wm.workspace_id
             WHERE u.id = :user_id AND w.id = :workspace_id
             LIMIT 1'
        );
        $stmt->execute([
            'user_id' => $rotated['userId'],
            'workspace_id' => $rotated['workspaceId'],
        ]);
        $row = $stmt->fetch();

        if (!is_array($row) || (int) $row['is_active'] !== 1) {
            $this->sessions->revokeFamily($rotated['familyId']);
            throw new HttpException(401, 'account_inactive', 'Account is disabled or removed from workspace.');
        }

        $ctx = new WorkspaceContext(
            (string) $row['id'],
            (string) $row['workspace_id'],
            (string) $row['role'],
            (string) $row['email'],
            (string) $row['full_name']
        );
        $accessToken = $this->jwt->issue($ctx);

        return Response::ok([
            'accessToken' => $accessToken,
            'expiresIn' => $this->jwt->ttlSeconds(),
            'user' => [
                'id' => $ctx->userId,
                'email' => $ctx->email,
                'fullName' => $ctx->fullName,
                'role' => $ctx->role,
                'workspaceId' => $ctx->workspaceId,
            ],
            'workspace' => [
                'id' => (string) $row['workspace_id'],
                'name' => (string) $row['workspace_name'],
                'defaultCountryCode' => (string) $row['default_country_code'],
                'defaultLocationCode' => (int) $row['default_location_code'],
            ],
        ])->withCookie(
            SessionService::COOKIE_NAME,
            $rotated['rawToken'],
            $rotated['expiresAtTs'],
            '/api/auth',
            $this->cookieSecure,
            true,
            'Strict'
        );
    }

    public function logout(Request $request): Response
    {
        $rawCookie = $request->cookie(SessionService::COOKIE_NAME);
        if ($rawCookie !== null && $rawCookie !== '') {
            $this->sessions->revokeByToken($rawCookie);
        }

        return Response::ok(['loggedOut' => true])->withCookie(
            SessionService::COOKIE_NAME,
            '',
            time() - 3600,
            '/api/auth',
            $this->cookieSecure,
            true,
            'Strict'
        );
    }

    public function me(Request $request, array $params, mixed $context): Response
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }

        $memberships = $this->fetchUserWorkspaces($context->userId);
        $activeWorkspace = null;
        foreach ($memberships as $m) {
            if ($m['workspace']['id'] === $context->workspaceId) {
                $activeWorkspace = $m['workspace'];
                break;
            }
        }
        if ($activeWorkspace === null) {
            throw new HttpException(403, 'forbidden', 'Workspace membership is no longer active.');
        }

        return Response::ok([
            'user' => [
                'id' => $context->userId,
                'email' => $context->email,
                'fullName' => $context->fullName,
                'role' => $context->role,
                'workspaceId' => $context->workspaceId,
            ],
            'workspace' => $activeWorkspace,
            'workspaces' => array_map(static fn (array $m): array => $m['workspace'] + ['role' => $m['role']], $memberships),
        ]);
    }

    public function listTeam(Request $request, array $params, mixed $context): Response
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.email, u.full_name, u.is_active, u.last_login_at, u.created_at, wm.role
             FROM workspace_members wm
             INNER JOIN users u ON u.id = wm.user_id
             WHERE wm.workspace_id = :workspace_id
             ORDER BY u.created_at ASC'
        );
        $stmt->execute(['workspace_id' => $context->workspaceId]);
        $rows = $stmt->fetchAll();

        $members = array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'email' => (string) $r['email'],
            'fullName' => (string) $r['full_name'],
            'role' => (string) $r['role'],
            'isActive' => (int) $r['is_active'] === 1,
            'lastLoginAt' => $r['last_login_at'] !== null ? (string) $r['last_login_at'] : null,
            'createdAt' => (string) $r['created_at'],
        ], $rows);

        return Response::ok(['members' => $members]);
    }

    public function inviteMember(Request $request, array $params, mixed $context): Response
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }

        $input = AuthContract::validateInvite($request->body());
        $now = gmdate('Y-m-d H:i:s');

        $existingStmt = $this->pdo->prepare('SELECT id, email, full_name, is_active FROM users WHERE email = :email LIMIT 1');
        $existingStmt->execute(['email' => $input['email']]);
        $existingUser = $existingStmt->fetch();

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            if (is_array($existingUser)) {
                $memberId = (string) $existingUser['id'];
                $dupCheck = $this->pdo->prepare(
                    'SELECT 1 FROM workspace_members WHERE workspace_id = :workspace_id AND user_id = :user_id LIMIT 1'
                );
                $dupCheck->execute(['workspace_id' => $context->workspaceId, 'user_id' => $memberId]);
                if ($dupCheck->fetch() !== false) {
                    throw new HttpException(409, 'member_exists', 'This user is already a member of the workspace.');
                }
            } else {
                $memberId = Uuid::v4();
                $hash = password_hash($input['password'], PASSWORD_BCRYPT, ['cost' => 12]);
                $insUser = $this->pdo->prepare(
                    'INSERT INTO users (id, email, password_hash, full_name, is_active, created_at)
                     VALUES (:id, :email, :password_hash, :full_name, 1, :created_at)'
                );
                $insUser->execute([
                    'id' => $memberId,
                    'email' => $input['email'],
                    'password_hash' => $hash,
                    'full_name' => $input['fullName'],
                    'created_at' => $now,
                ]);
            }

            $insMember = $this->pdo->prepare(
                'INSERT INTO workspace_members (workspace_id, user_id, role, created_at)
                 VALUES (:workspace_id, :user_id, :role, :created_at)'
            );
            $insMember->execute([
                'workspace_id' => $context->workspaceId,
                'user_id' => $memberId,
                'role' => $input['role'],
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

        return Response::ok([
            'member' => [
                'id' => $memberId,
                'email' => $input['email'],
                'fullName' => is_array($existingUser) ? (string) $existingUser['full_name'] : $input['fullName'],
                'role' => $input['role'],
                'isActive' => true,
            ],
        ], 201);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateMemberRole(Request $request, array $params, mixed $context): Response
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }

        $targetUserId = (string) ($params['userId'] ?? '');
        if (!Uuid::isValid($targetUserId)) {
            throw new HttpException(422, 'validation_error', 'Invalid target user ID.');
        }

        $input = AuthContract::validateRoleUpdate($request->body());

        $checkStmt = $this->pdo->prepare(
            'SELECT u.id, u.email, u.full_name, u.is_active, wm.role
             FROM workspace_members wm
             INNER JOIN users u ON u.id = wm.user_id
             WHERE wm.workspace_id = :workspace_id AND wm.user_id = :user_id
             LIMIT 1'
        );
        $checkStmt->execute([
            'workspace_id' => $context->workspaceId,
            'user_id' => $targetUserId,
        ]);
        $member = $checkStmt->fetch();
        if (!is_array($member)) {
            throw new HttpException(404, 'member_not_found', 'Team member not found in active workspace.');
        }

        $targetUserId = (string) $member['id'];
        if ($targetUserId === $context->userId && (($input['isActive'] ?? true) === false || (isset($input['role']) && $input['role'] !== 'admin'))) {
            throw new HttpException(422, 'self_lockout_blocked', 'You cannot demote or deactivate your own administrator account.');
        }

        $nextRole = $input['role'] ?? (string) $member['role'];
        $nextActive = array_key_exists('isActive', $input) ? (bool) $input['isActive'] : ((int) $member['is_active'] === 1);

        $this->pdo->beginTransaction();
        try {
            if (array_key_exists('isActive', $input)) {
                (new \App\Repositories\ClientRepository($this->pdo, $context))->setMemberStatus($targetUserId, $nextActive);
            }
            if (isset($input['role'])) {
                $upRole = $this->pdo->prepare(
                    'UPDATE workspace_members SET role = :role WHERE workspace_id = :workspace_id AND user_id = :user_id'
                );
                $upRole->execute([
                    'role' => $nextRole,
                    'workspace_id' => $context->workspaceId,
                    'user_id' => $targetUserId,
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }

        return Response::ok([
            'member' => [
                'id' => (string) $member['id'],
                'email' => (string) $member['email'],
                'fullName' => (string) $member['full_name'],
                'role' => $nextRole,
                'isActive' => $nextActive,
            ],
        ]);
    }

    /**
     * @return list<array{role: string, workspace: array<string, mixed>}>
     */
    private function fetchUserWorkspaces(string $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT w.id, w.name, w.default_country_code, w.default_location_code, wm.role
             FROM workspace_members wm
             INNER JOIN workspaces w ON w.id = wm.workspace_id
             WHERE wm.user_id = :user_id
             ORDER BY w.created_at ASC'
        );
        $stmt->execute(['user_id' => $userId]);
        $rows = $stmt->fetchAll();

        return array_map(static fn (array $r): array => [
            'role' => (string) $r['role'],
            'workspace' => [
                'id' => (string) $r['id'],
                'name' => (string) $r['name'],
                'defaultCountryCode' => (string) $r['default_country_code'],
                'defaultLocationCode' => (int) $r['default_location_code'],
            ],
        ], $rows);
    }
}

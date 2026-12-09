<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\HttpException;
use App\Core\Uuid;
use PDO;

final class SessionService
{
    public const COOKIE_NAME = 'sldm_refresh';

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $refreshTtlDays = 30,
    ) {
    }

    public function refreshTtlSeconds(): int
    {
        return $this->refreshTtlDays * 86400;
    }

    /**
     * @return array{rawToken: string, sessionId: string, familyId: string, expiresAtTs: int}
     */
    public function issue(
        string $userId,
        string $workspaceId,
        string $ip,
        string $userAgent,
        ?string $familyId = null
    ): array {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $sessionId = Uuid::v4();
        $resolvedFamily = $familyId ?? Uuid::v4();
        $nowTs = time();
        $expiresAtTs = $nowTs + $this->refreshTtlSeconds();

        $stmt = $this->pdo->prepare(
            'INSERT INTO auth_sessions (
                id, user_id, workspace_id, token_family_id, refresh_token_hash,
                ip_address, user_agent, expires_at, revoked_at, created_at
            ) VALUES (
                :id, :user_id, :workspace_id, :family_id, :token_hash,
                :ip_address, :user_agent, :expires_at, NULL, :created_at
            )'
        );
        $stmt->execute([
            'id' => $sessionId,
            'user_id' => $userId,
            'workspace_id' => $workspaceId,
            'family_id' => $resolvedFamily,
            'token_hash' => $tokenHash,
            'ip_address' => substr($ip, 0, 45),
            'user_agent' => substr($userAgent, 0, 255),
            'expires_at' => gmdate('Y-m-d H:i:s', $expiresAtTs),
            'created_at' => gmdate('Y-m-d H:i:s', $nowTs),
        ]);

        return [
            'rawToken' => $rawToken,
            'sessionId' => $sessionId,
            'familyId' => $resolvedFamily,
            'expiresAtTs' => $expiresAtTs,
        ];
    }

    /**
     * Rotates an active refresh token. Re-presentation of an already-revoked token
     * triggers immediate revocation of the entire token family.
     *
     * @return array{rawToken: string, sessionId: string, familyId: string, expiresAtTs: int, userId: string, workspaceId: string}
     */
    public function rotate(string $rawRefreshToken, string $ip, string $userAgent): array
    {
        if (trim($rawRefreshToken) === '') {
            throw new HttpException(401, 'missing_refresh_token', 'Refresh session cookie is missing.');
        }

        $tokenHash = hash('sha256', $rawRefreshToken);
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, workspace_id, token_family_id, expires_at, revoked_at
             FROM auth_sessions
             WHERE refresh_token_hash = :token_hash
             LIMIT 1'
        );
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            throw new HttpException(401, 'invalid_refresh_token', 'Refresh session is invalid.');
        }

        $familyId = (string) $row['token_family_id'];
        $now = gmdate('Y-m-d H:i:s');

        // Replay attack detection: revoked token presented again -> revoke entire session family
        if ($row['revoked_at'] !== null) {
            $this->revokeFamily($familyId);
            throw new HttpException(
                401,
                'token_replay_detected',
                'Refresh token reuse detected. All sessions in this family have been revoked.'
            );
        }

        if ((string) $row['expires_at'] <= $now) {
            $revoke = $this->pdo->prepare('UPDATE auth_sessions SET revoked_at = :now WHERE id = :id AND revoked_at IS NULL');
            $revoke->execute(['now' => $now, 'id' => $row['id']]);
            throw new HttpException(401, 'refresh_token_expired', 'Refresh session has expired. Sign in again.');
        }

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $markOld = $this->pdo->prepare(
                'UPDATE auth_sessions SET revoked_at = :now WHERE id = :id AND revoked_at IS NULL'
            );
            $markOld->execute(['now' => $now, 'id' => $row['id']]);
            if ($markOld->rowCount() !== 1) {
                if ($startedTx && $this->pdo->inTransaction()) {
                    $this->pdo->commit();
                }
                $this->revokeFamily($familyId);
                throw new HttpException(
                    401,
                    'token_replay_detected',
                    'Concurrent refresh reuse detected. All sessions in this family have been revoked.'
                );
            }

            $issued = $this->issue(
                (string) $row['user_id'],
                (string) $row['workspace_id'],
                $ip,
                $userAgent,
                $familyId
            );

            if ($startedTx) {
                $this->pdo->commit();
            }

            return $issued + [
                'userId' => (string) $row['user_id'],
                'workspaceId' => (string) $row['workspace_id'],
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function revokeFamily(string $familyId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_sessions SET revoked_at = :now WHERE token_family_id = :family_id AND revoked_at IS NULL'
        );
        $stmt->execute([
            'now' => gmdate('Y-m-d H:i:s'),
            'family_id' => $familyId,
        ]);
    }

    public function revokeByToken(string $rawRefreshToken): void
    {
        if (trim($rawRefreshToken) === '') {
            return;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE auth_sessions SET revoked_at = :now WHERE refresh_token_hash = :token_hash AND revoked_at IS NULL'
        );
        $stmt->execute([
            'now' => gmdate('Y-m-d H:i:s'),
            'token_hash' => hash('sha256', $rawRefreshToken),
        ]);
    }
}

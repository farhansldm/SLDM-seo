<?php

declare(strict_types=1);

namespace App\Queue;

use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Uuid;
use PDO;
use Throwable;

final class JobQueue
{
    private const DEFAULT_STALE_MINUTES = 10;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?Logger $logger = null,
    ) {
    }

    /**
     * Enqueues a background job strictly bound to a workspace (and optional project).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function enqueue(
        string $workspaceId,
        ?string $projectId,
        string $jobType,
        array $payload,
        int $maxAttempts = 3,
        ?string $jobId = null
    ): array {
        $id = $jobId ?? Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $encodedPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encodedPayload === false) {
            throw new HttpException(400, 'invalid_payload', 'Unable to encode job payload.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO job_queue (
                id, workspace_id, project_id, job_type, payload_json, status,
                attempts, max_attempts, progress_pct, progress_message,
                available_at, created_at
            ) VALUES (
                :id, :workspace_id, :project_id, :job_type, :payload_json, :status,
                0, :max_attempts, 0, :progress_message,
                :available_at, :created_at
            )'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'job_type' => $jobType,
            'payload_json' => $encodedPayload,
            'status' => 'pending',
            'max_attempts' => max(1, min(10, $maxAttempts)),
            'progress_message' => 'Queued for worker execution',
            'available_at' => $now,
            'created_at' => $now,
        ]);

        return $this->findScoped($workspaceId, $id) ?? ['id' => $id, 'status' => 'pending'];
    }

    /**
     * Atomically claims the next runnable job.
     * Uses SELECT ... FOR UPDATE SKIP LOCKED on MySQL 8.0+ and atomic UPDATE ... LIMIT 1 fallback on MariaDB.
     *
     * @return array<string, mixed>|null
     */
    public function claimNext(string $workerId): ?array
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $now = gmdate('Y-m-d H:i:s');
        $claimTag = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', $workerId) ?: 'worker', 0, 44)
            . ':' . bin2hex(random_bytes(8));

        if ($driver === 'mysql') {
            if ($this->supportsSkipLocked()) {
                return $this->claimWithSkipLocked($claimTag, $now);
            }
            return $this->claimWithAtomicUpdate($claimTag, $now);
        }

        return $this->claimWithPortableTransaction($claimTag, $now);
    }

    /**
     * Recovers stale processing jobs whose worker died silently (> staleMinutes old).
     *
     * @return array{requeued: int, deadLettered: int, jobIds: list<string>}
     */
    public function recoverStaleLocks(int $staleMinutes = self::DEFAULT_STALE_MINUTES): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(1, $staleMinutes) * 60));
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            "SELECT id, workspace_id, project_id, job_type, attempts, max_attempts, payload_json
             FROM job_queue
             WHERE status = 'processing' AND locked_at IS NOT NULL AND locked_at <= :cutoff"
        );
        $stmt->execute(['cutoff' => $cutoff]);
        $staleRows = $stmt->fetchAll();

        $requeued = 0;
        $deadLettered = 0;
        $jobIds = [];

        foreach ($staleRows as $row) {
            $jobId = (string) $row['id'];
            $attempts = (int) $row['attempts'];
            $maxAttempts = (int) $row['max_attempts'];
            $jobIds[] = $jobId;

            if ($attempts < $maxAttempts) {
                $upd = $this->pdo->prepare(
                    "UPDATE job_queue
                     SET status = 'pending',
                         locked_at = NULL,
                         locked_by = NULL,
                         available_at = :available_at,
                         progress_message = 'Recovered from stale worker lock'
                     WHERE id = :id AND status = 'processing'"
                );
                $upd->execute(['available_at' => $now, 'id' => $jobId]);
                $requeued += $upd->rowCount();
            } else {
                $errMsg = 'Job exhausted max_attempts after stale worker lock timeout.';
                $upd = $this->pdo->prepare(
                    "UPDATE job_queue
                     SET status = 'dead',
                         locked_at = NULL,
                         locked_by = NULL,
                         last_error = :last_error,
                         progress_message = 'Moved to dead-letter queue'
                     WHERE id = :id AND status = 'processing'"
                );
                $upd->execute(['last_error' => $errMsg, 'id' => $jobId]);
                $deadLettered += $upd->rowCount();

                // Synchronize linked audit_run if dead-lettered
                $auditStmt = $this->pdo->prepare(
                    "UPDATE audit_runs
                     SET status = 'failed',
                         error_message = :error_message,
                         completed_at = :completed_at
                     WHERE job_id = :job_id AND status IN ('queued', 'running')"
                );
                $auditStmt->execute([
                    'error_message' => $errMsg,
                    'completed_at' => $now,
                    'job_id' => $jobId,
                ]);
            }
        }

        if ($requeued > 0 || $deadLettered > 0) {
            $this->logger?->warning('Recovered stale queue locks', [
                'requeued' => $requeued,
                'deadLettered' => $deadLettered,
                'jobIds' => $jobIds,
            ]);
        }

        return [
            'requeued' => $requeued,
            'deadLettered' => $deadLettered,
            'jobIds' => $jobIds,
        ];
    }

    public function updateProgress(string $jobId, int $progressPct, string $message): void
    {
        $pct = max(0, min(100, $progressPct));
        $cleanMsg = substr(trim($message), 0, 255);
        $stmt = $this->pdo->prepare(
            'UPDATE job_queue SET progress_pct = :pct, progress_message = :msg WHERE id = :id'
        );
        $stmt->execute([
            'pct' => $pct,
            'msg' => $cleanMsg,
            'id' => $jobId,
        ]);
    }

    public function markCompleted(string $jobId, string $message = 'Completed'): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "UPDATE job_queue
             SET status = 'completed',
                 progress_pct = 100,
                 progress_message = :msg,
                 locked_at = NULL,
                 locked_by = NULL,
                 completed_at = :completed_at
             WHERE id = :id"
        );
        $stmt->execute([
            'msg' => substr($message, 0, 255),
            'completed_at' => $now,
            'id' => $jobId,
        ]);
    }

    /**
     * Marks a failed attempt with exponential retry backoff or moves permanently to dead-letter status.
     */
    public function markFailedOrRetry(string $jobId, string $errorMessage): string
    {
        $stmt = $this->pdo->prepare(
            'SELECT attempts, max_attempts FROM job_queue WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $jobId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return 'missing';
        }

        $attempts = (int) $row['attempts'];
        $maxAttempts = (int) $row['max_attempts'];
        $cleanError = substr(trim($errorMessage), 0, 2000);

        if ($attempts < $maxAttempts) {
            // Exponential backoff: attempt 1 -> 60s, attempt 2 -> 120s, attempt 3 -> 240s
            $delaySeconds = (int) (pow(2, max(1, $attempts)) * 30);
            $nextAvailable = gmdate('Y-m-d H:i:s', time() + $delaySeconds);

            $upd = $this->pdo->prepare(
                "UPDATE job_queue
                 SET status = 'pending',
                     available_at = :available_at,
                     locked_at = NULL,
                     locked_by = NULL,
                     last_error = :last_error,
                     progress_message = :msg
                 WHERE id = :id"
            );
            $upd->execute([
                'available_at' => $nextAvailable,
                'last_error' => $cleanError,
                'msg' => sprintf('Retry scheduled in %ds (attempt %d/%d)', $delaySeconds, $attempts, $maxAttempts),
                'id' => $jobId,
            ]);
            return 'pending';
        }

        $upd = $this->pdo->prepare(
            "UPDATE job_queue
             SET status = 'dead',
                 locked_at = NULL,
                 locked_by = NULL,
                 last_error = :last_error,
                 progress_message = 'Moved to dead-letter queue after max retries'
             WHERE id = :id"
        );
        $upd->execute([
            'last_error' => $cleanError,
            'id' => $jobId,
        ]);
        return 'dead';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findScoped(string $workspaceId, string $jobId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, workspace_id, project_id, job_type, payload_json, status,
                    attempts, max_attempts, progress_pct, progress_message, last_error,
                    available_at, locked_at, locked_by, completed_at, created_at
             FROM job_queue
             WHERE id = :id AND workspace_id = :workspace_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $jobId, 'workspace_id' => $workspaceId]);
        $row = $stmt->fetch();
        return is_array($row) ? $this->formatJobRow($row) : null;
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function recordHeartbeat(string $serviceKey, array $meta = []): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $metaJson = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

        $check = $this->pdo->prepare('SELECT service_key FROM system_heartbeats WHERE service_key = :k LIMIT 1');
        $check->execute(['k' => $serviceKey]);
        if ($check->fetch() !== false) {
            $upd = $this->pdo->prepare(
                'UPDATE system_heartbeats SET last_ran_at = :now, meta_json = :meta WHERE service_key = :k'
            );
            $upd->execute(['now' => $now, 'meta' => $metaJson, 'k' => $serviceKey]);
            return;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO system_heartbeats (service_key, last_ran_at, meta_json) VALUES (:k, :now, :meta)'
        );
        $ins->execute(['k' => $serviceKey, 'now' => $now, 'meta' => $metaJson]);
    }

    private function supportsSkipLocked(): bool
    {
        $version = (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
        if ($version === '') {
            return false;
        }
        if (stripos($version, 'mariadb') !== false) {
            return false;
        }
        if (preg_match('/^(\d+\.\d+\.\d+)/', $version, $m) === 1) {
            return version_compare($m[1], '8.0.0', '>=');
        }
        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function claimWithSkipLocked(string $claimTag, string $now): ?array
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $sel = $this->pdo->prepare(
                "SELECT id
                 FROM job_queue
                 WHERE status = 'pending' AND available_at <= :now
                 ORDER BY created_at ASC
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED"
            );
            $sel->execute(['now' => $now]);
            $jobId = $sel->fetchColumn();

            if (!is_string($jobId) || $jobId === '') {
                if ($startedTx && $this->pdo->inTransaction()) {
                    $this->pdo->commit();
                }
                return null;
            }

            $upd = $this->pdo->prepare(
                "UPDATE job_queue
                 SET status = 'processing',
                     locked_at = :locked_at,
                     locked_by = :locked_by,
                     attempts = attempts + 1
                 WHERE id = :id"
            );
            $upd->execute([
                'locked_at' => $now,
                'locked_by' => $claimTag,
                'id' => $jobId,
            ]);

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $this->fetchRawById($jobId);
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * MariaDB-compatible atomic claim using UPDATE ... ORDER BY ... LIMIT 1.
     *
     * @return array<string, mixed>|null
     */
    private function claimWithAtomicUpdate(string $claimTag, string $now): ?array
    {
        $upd = $this->pdo->prepare(
            "UPDATE job_queue
             SET status = 'processing',
                 locked_at = :locked_at,
                 locked_by = :locked_by,
                 attempts = attempts + 1
             WHERE status = 'pending'
               AND available_at <= :available_now
               AND locked_by IS NULL
             ORDER BY created_at ASC
             LIMIT 1"
        );
        $upd->execute([
            'locked_at' => $now,
            'locked_by' => $claimTag,
            'available_now' => $now,
        ]);

        if ($upd->rowCount() === 0) {
            return null;
        }

        $sel = $this->pdo->prepare(
            "SELECT id, workspace_id, project_id, job_type, payload_json, status,
                    attempts, max_attempts, progress_pct, progress_message, last_error,
                    available_at, locked_at, locked_by, completed_at, created_at
             FROM job_queue
             WHERE locked_by = :locked_by AND status = 'processing'
             LIMIT 1"
        );
        $sel->execute(['locked_by' => $claimTag]);
        $row = $sel->fetch();
        return is_array($row) ? $this->formatJobRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function claimWithPortableTransaction(string $claimTag, string $now): ?array
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $sel = $this->pdo->prepare(
                "SELECT id
                 FROM job_queue
                 WHERE status = 'pending' AND available_at <= :now
                 ORDER BY created_at ASC
                 LIMIT 1"
            );
            $sel->execute(['now' => $now]);
            $jobId = $sel->fetchColumn();

            if (!is_string($jobId) || $jobId === '') {
                if ($startedTx && $this->pdo->inTransaction()) {
                    $this->pdo->commit();
                }
                return null;
            }

            $upd = $this->pdo->prepare(
                "UPDATE job_queue
                 SET status = 'processing',
                     locked_at = :locked_at,
                     locked_by = :locked_by,
                     attempts = attempts + 1
                 WHERE id = :id AND status = 'pending'"
            );
            $upd->execute([
                'locked_at' => $now,
                'locked_by' => $claimTag,
                'id' => $jobId,
            ]);

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            if ($upd->rowCount() === 0) {
                return null;
            }

            return $this->fetchRawById($jobId);
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRawById(string $jobId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, workspace_id, project_id, job_type, payload_json, status,
                    attempts, max_attempts, progress_pct, progress_message, last_error,
                    available_at, locked_at, locked_by, completed_at, created_at
             FROM job_queue
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $jobId]);
        $row = $stmt->fetch();
        return is_array($row) ? $this->formatJobRow($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatJobRow(array $row): array
    {
        $payload = is_string($row['payload_json'] ?? null)
            ? json_decode($row['payload_json'], true)
            : [];

        return [
            'id' => (string) $row['id'],
            'workspaceId' => (string) $row['workspace_id'],
            'projectId' => $row['project_id'] !== null ? (string) $row['project_id'] : null,
            'jobType' => (string) $row['job_type'],
            'payload' => is_array($payload) ? $payload : [],
            'status' => (string) $row['status'],
            'attempts' => (int) $row['attempts'],
            'maxAttempts' => (int) $row['max_attempts'],
            'progressPct' => (int) $row['progress_pct'],
            'progressMessage' => (string) ($row['progress_message'] ?? ''),
            'lastError' => $row['last_error'] !== null ? (string) $row['last_error'] : null,
            'availableAt' => (string) $row['available_at'],
            'lockedAt' => $row['locked_at'] !== null ? (string) $row['locked_at'] : null,
            'lockedBy' => $row['locked_by'] !== null ? (string) $row['locked_by'] : null,
            'completedAt' => $row['completed_at'] !== null ? (string) $row['completed_at'] : null,
            'createdAt' => (string) $row['created_at'],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\HttpException;
use PDO;

final class RateLimiter
{
    public const MAX_LOGIN_ATTEMPTS = 5;
    public const WINDOW_SECONDS = 900;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function assertAllowed(string $key, int $maxAttempts = self::MAX_LOGIN_ATTEMPTS): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT attempts, window_expires_at FROM auth_rate_limits WHERE rate_key = :rate_key LIMIT 1'
        );
        $stmt->execute(['rate_key' => $this->normalizeKey($key)]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return;
        }

        $now = gmdate('Y-m-d H:i:s');
        if ((string) $row['window_expires_at'] <= $now) {
            $this->clear($key);
            return;
        }

        if ((int) $row['attempts'] >= $maxAttempts) {
            throw new HttpException(
                429,
                'rate_limited',
                'Too many failed login attempts. Wait 15 minutes before trying again.'
            );
        }
    }

    public function recordFailure(string $key, int $windowSeconds = self::WINDOW_SECONDS): int
    {
        $normKey = $this->normalizeKey($key);
        $nowTs = time();
        $now = gmdate('Y-m-d H:i:s', $nowTs);
        $nextExpiry = gmdate('Y-m-d H:i:s', $nowTs + $windowSeconds);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT attempts, window_expires_at FROM auth_rate_limits WHERE rate_key = :rate_key LIMIT 1'
            );
            $stmt->execute(['rate_key' => $normKey]);
            $row = $stmt->fetch();

            if (!is_array($row) || (string) $row['window_expires_at'] <= $now) {
                $attempts = 1;
                if (is_array($row)) {
                    $up = $this->pdo->prepare(
                        'UPDATE auth_rate_limits SET attempts = :attempts, window_expires_at = :expires WHERE rate_key = :rate_key'
                    );
                    $up->execute(['attempts' => $attempts, 'expires' => $nextExpiry, 'rate_key' => $normKey]);
                } else {
                    $ins = $this->pdo->prepare(
                        'INSERT INTO auth_rate_limits (rate_key, attempts, window_expires_at) VALUES (:rate_key, :attempts, :expires)'
                    );
                    $ins->execute(['rate_key' => $normKey, 'attempts' => $attempts, 'expires' => $nextExpiry]);
                }
            } else {
                $attempts = (int) $row['attempts'] + 1;
                $up = $this->pdo->prepare(
                    'UPDATE auth_rate_limits SET attempts = :attempts WHERE rate_key = :rate_key'
                );
                $up->execute(['attempts' => $attempts, 'rate_key' => $normKey]);
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
            return $attempts;
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function clear(string $key): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM auth_rate_limits WHERE rate_key = :rate_key');
        $stmt->execute(['rate_key' => $this->normalizeKey($key)]);
    }

    private function normalizeKey(string $key): string
    {
        return hash('sha256', strtolower(trim($key)));
    }
}

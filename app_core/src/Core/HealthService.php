<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use Throwable;

final class HealthService
{
    public const MAX_CRON_AGE_SECONDS = 180;

    /**
     * Checks MySQL connectivity, storage directory writability, and process_queue.php cron heartbeat age.
     *
     * @param array<string, mixed> $config
     * @return array{
     *   statusCode: int,
     *   payload: array<string, mixed>
     * }
     */
    public static function check(PDO $pdo, array $config = [], ?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        $warnings = [];
        $dbOk = true;

        try {
            $pdo->query('SELECT 1');
        } catch (Throwable $e) {
            $dbOk = false;
            error_log('LemonBoard health DB check failed: ' . $e->getMessage());
            $warnings[] = 'Database connection check failed.';
        }

        $storageCfg = is_array($config['storage'] ?? null) ? $config['storage'] : [];
        $exportsPath = isset($storageCfg['exports_path']) && is_string($storageCfg['exports_path']) && $storageCfg['exports_path'] !== ''
            ? $storageCfg['exports_path']
            : (defined('SLDM_EXPORTS_PATH') ? SLDM_EXPORTS_PATH : dirname(__DIR__, 3) . '/storage/exports');
        $logsPath = isset($storageCfg['logs_path']) && is_string($storageCfg['logs_path']) && $storageCfg['logs_path'] !== ''
            ? $storageCfg['logs_path']
            : (defined('SLDM_LOGS_PATH') ? SLDM_LOGS_PATH : dirname(__DIR__, 3) . '/storage/logs');

        $exportsWritable = is_dir($exportsPath) && is_writable($exportsPath);
        $logsWritable = is_dir($logsPath) && is_writable($logsPath);

        if (!$exportsWritable) {
            $warnings[] = "Exports directory is missing or not writable ({$exportsPath}).";
        }
        if (!$logsWritable) {
            $warnings[] = "Logs directory is missing or not writable ({$logsPath}).";
        }

        $lastRanAt = null;
        $ageSeconds = null;
        $cronHealthy = false;

        if ($dbOk) {
            try {
                $stmt = $pdo->prepare(
                    "SELECT last_ran_at FROM system_heartbeats WHERE service_key = 'cron_queue_worker' LIMIT 1"
                );
                $stmt->execute();
                $rawTs = $stmt->fetchColumn();
                if (is_string($rawTs) && $rawTs !== '') {
                    $lastRanAt = $rawTs;
                    $ranTs = strtotime($rawTs . ' UTC') ?: strtotime($rawTs);
                    if ($ranTs !== false) {
                        $ageSeconds = max(0, $now - $ranTs);
                        $cronHealthy = $ageSeconds <= self::MAX_CRON_AGE_SECONDS;
                    }
                }
            } catch (Throwable) {
                $cronHealthy = false;
            }
        }

        if (!$cronHealthy) {
            $warnings[] = $ageSeconds === null
                ? 'cPanel cron worker heartbeat has not been recorded yet.'
                : "cPanel cron worker heartbeat is stale ({$ageSeconds}s ago; max " . self::MAX_CRON_AGE_SECONDS . 's).';
        }

        $status = !$dbOk
            ? 'down'
            : ((!$cronHealthy || !$exportsWritable || !$logsWritable) ? 'degraded' : 'ok');

        return [
            'statusCode' => $dbOk ? 200 : 503,
            'payload' => [
                'status' => $status,
                'db' => $dbOk ? 'ok' : 'error',
                'phase' => 6,
                'runtime' => 'php-' . PHP_VERSION,
                'storage' => [
                    'exportsWritable' => $exportsWritable,
                    'logsWritable' => $logsWritable,
                ],
                'cron' => [
                    'serviceKey' => 'cron_queue_worker',
                    'healthy' => $cronHealthy,
                    'lastRanAt' => $lastRanAt,
                    'ageSeconds' => $ageSeconds,
                    'maxAllowedSeconds' => self::MAX_CRON_AGE_SECONDS,
                ],
                'warnings' => $warnings,
                'timestamp' => gmdate('c', $now),
            ],
        ];
    }
}

<?php

declare(strict_types=1);

/**
 * cPanel Cron Queue Worker (* * * * *):
 *   php /home/cpanel_user/app_core/cron/process_queue.php
 *
 * Guarantees:
 * - Non-overlapping execution via advisory flock()
 * - Stale worker lock recovery (> 10 minutes in 'processing')
 * - Strict 50s wall-clock & 180 MB CloudLinux RAM budget before claiming each job
 * - Heartbeat telemetry written to system_heartbeats on every invocation
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/bootstrap.php';

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Logger;
use App\Crawler\BrowserRenderer;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use App\Queue\CrawlWorker;
use App\Queue\JobQueue;
use App\Telemetry\GscClient;

$startMicro = microtime(true);
$maxSeconds = defined('SLDM_WORKER_MAX_SECONDS') ? (float) SLDM_WORKER_MAX_SECONDS : 50.0;
$maxMemoryBytes = defined('SLDM_WORKER_MAX_MEMORY_BYTES') ? (int) SLDM_WORKER_MAX_MEMORY_BYTES : (180 * 1024 * 1024);
$staleMinutes = defined('SLDM_STALE_LOCK_MINUTES') ? (int) SLDM_STALE_LOCK_MINUTES : 10;

$logsDir = defined('SLDM_LOGS_PATH') ? SLDM_LOGS_PATH : dirname(__DIR__, 2) . '/storage/logs';
if (!is_dir($logsDir)) {
    @mkdir($logsDir, 0750, true);
}

$lockPath = $logsDir . DIRECTORY_SEPARATOR . 'process_queue.lock';
$lockHandle = @fopen($lockPath, 'c+');
if ($lockHandle === false) {
    fwrite(STDERR, "Unable to open cron lock file at {$lockPath}\n");
    exit(1);
}

if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    // Another cron invocation is already running cleanly; exit without overlapping
    fclose($lockHandle);
    exit(0);
}

$logger = new Logger();
$config = is_array($GLOBALS['sldm_config'] ?? null) ? $GLOBALS['sldm_config'] : [];
$dbCfg = is_array($config['db'] ?? null) ? $config['db'] : [];

$workerId = gethostname() . '-' . getmypid();
$processed = 0;
$failed = 0;
$recovered = ['requeued' => 0, 'deadLettered' => 0];

try {
    $config = is_array($GLOBALS['sldm_config'] ?? null) ? $GLOBALS['sldm_config'] : [];
    $dbCfg = is_array($config['db'] ?? null) ? $config['db'] : [];
    $appCfg = is_array($config['app'] ?? null) ? $config['app'] : [];
    $telemetryCfg = is_array($config['telemetry'] ?? null) ? $config['telemetry'] : [];

    $pdo = Database::instance($dbCfg);
    $queue = new JobQueue($pdo, $logger);
    $http = new SafeHttpClient(
        null,
        null,
        defined('SLDM_CRAWL_CONNECT_TIMEOUT_SEC') ? SLDM_CRAWL_CONNECT_TIMEOUT_SEC : 5,
        defined('SLDM_CRAWL_TIMEOUT_SEC') ? SLDM_CRAWL_TIMEOUT_SEC : 10,
        defined('SLDM_CRAWL_MAX_BODY_BYTES') ? SLDM_CRAWL_MAX_BODY_BYTES : 5242880,
        defined('SLDM_CRAWL_MAX_REDIRECT_HOPS') ? SLDM_CRAWL_MAX_REDIRECT_HOPS : 5
    );
    $dom = new DomAnalyzer();
    $crawlWorker = new CrawlWorker($pdo, $queue, $http, $dom, $logger, new BrowserRenderer());
    $masterKey = trim((string) ($appCfg['master_key'] ?? ''));
    if ($masterKey === '') {
        throw new RuntimeException('app.master_key must be configured in app_core/config/env.php.');
    }
    $crypto = new Crypto($masterKey);
    $gscClient = new GscClient(
        $pdo,
        $crypto,
        (string) ($telemetryCfg['gsc_client_id'] ?? ''),
        (string) ($telemetryCfg['gsc_client_secret'] ?? ''),
        null,
        $logger
    );

    $recovered = $queue->recoverStaleLocks($staleMinutes);

    while (true) {
        $elapsed = microtime(true) - $startMicro;
        $memUsed = memory_get_usage(true);

        if ($elapsed >= $maxSeconds || $memUsed >= $maxMemoryBytes) {
            $logger->info('Queue worker stopping before resource budget ceiling', [
                'elapsedSeconds' => round($elapsed, 2),
                'memoryBytes' => $memUsed,
                'processed' => $processed,
            ]);
            break;
        }

        $job = $queue->claimNext($workerId);
        if ($job === null) {
            break;
        }

        try {
            $jobType = (string) ($job['jobType'] ?? '');
            if ($jobType === 'crawl_audit') {
                $crawlWorker->handleJob($job);
            } elseif ($jobType === 'gsc_sync') {
                $jobPayload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
                $queue->updateProgress((string) $job['id'], 20, 'Fetching Search Analytics from Google Search Console');
                $syncResult = $gscClient->syncProjectSnapshots(
                    (string) ($job['workspaceId'] ?? ''),
                    (string) ($jobPayload['projectId'] ?? $job['projectId'] ?? ''),
                    isset($jobPayload['startDate']) ? (string) $jobPayload['startDate'] : null,
                    isset($jobPayload['endDate']) ? (string) $jobPayload['endDate'] : null
                );
                $queue->markCompleted(
                    (string) $job['id'],
                    sprintf('Synced %d GSC page-query rows', (int) $syncResult['syncedRows'])
                );
            } else {
                throw new RuntimeException("Unsupported job type '{$jobType}'.");
            }
            $processed++;
        } catch (Throwable $jobError) {
            $failed++;
            $nextState = $queue->markFailedOrRetry((string) $job['id'], $jobError->getMessage());
            $logger->warning('Queued job execution failed', [
                'jobId' => $job['id'],
                'jobType' => $job['jobType'] ?? 'unknown',
                'nextState' => $nextState,
                'error' => $jobError->getMessage(),
            ]);
        }

        gc_collect_cycles();
    }

    $queue->recordHeartbeat('cron_queue_worker', [
        'workerId' => $workerId,
        'processedJobs' => $processed,
        'failedJobs' => $failed,
        'requeuedStale' => (int) ($recovered['requeued'] ?? 0),
        'deadStale' => (int) ($recovered['deadLettered'] ?? 0),
        'elapsedSeconds' => round(microtime(true) - $startMicro, 3),
        'peakMemoryBytes' => memory_get_peak_usage(true),
    ]);
} catch (Throwable $e) {
    $logger->error('Cron worker fatal error', [
        'workerId' => $workerId,
        'error' => $e->getMessage(),
    ]);
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    exit(1);
}

flock($lockHandle, LOCK_UN);
fclose($lockHandle);
exit(0);

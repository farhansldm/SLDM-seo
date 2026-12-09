<?php

declare(strict_types=1);

/**
 * Nightly 14d/28d GSC Outcome & Spearman Weight Calibration Cron (02:00 AM UTC -> 0 2 * * *):
 *   php /home/cpanel_user/app_core/cron/gsc_outcomes.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/bootstrap.php';

use App\Core\Database;
use App\Core\Logger;
use App\LearningAgent\EmbeddingClient;
use App\LearningAgent\WeightCalibrator;
use App\Queue\JobQueue;

$logsDir = defined('SLDM_LOGS_PATH') ? SLDM_LOGS_PATH : dirname(__DIR__, 2) . '/storage/logs';
if (!is_dir($logsDir)) {
    @mkdir($logsDir, 0750, true);
}

$lockHandle = @fopen($logsDir . DIRECTORY_SEPARATOR . 'gsc_outcomes.lock', 'c+');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    if (is_resource($lockHandle)) {
        fclose($lockHandle);
    }
    exit(0);
}

$logger = new Logger();
$config = is_array($GLOBALS['sldm_config'] ?? null) ? $GLOBALS['sldm_config'] : [];
$dbCfg = is_array($config['db'] ?? null) ? $config['db'] : [];
$llmCfg = is_array($config['llm'] ?? null) ? $config['llm'] : [];

try {
    $pdo = Database::instance($dbCfg);
    $embeddings = new EmbeddingClient(
        (string) ($llmCfg['provider'] ?? 'gemini'),
        (string) ($llmCfg['api_key'] ?? ''),
        (string) ($llmCfg['embedding_model'] ?? 'text-embedding-004'),
        (int) ($llmCfg['timeout_seconds'] ?? 20),
        null,
        $logger
    );

    $calibrator = new WeightCalibrator($pdo, $embeddings);
    $outcomeSummary = $calibrator->evaluateAppliedOutcomes();

    // Calibrate weights per active workspace & industry tag
    $wsRows = $pdo->query('SELECT DISTINCT workspace_id, industry_tag FROM projects')->fetchAll();
    $calibratedCount = 0;
    foreach ($wsRows as $row) {
        $cal = $calibrator->calibrateIndustryWeights((string) $row['workspace_id'], (string) ($row['industry_tag'] ?: 'general'));
        if (!empty($cal['updated'])) {
            $calibratedCount++;
        }
    }

    $meta = $outcomeSummary + ['industriesCalibrated' => $calibratedCount];
    (new JobQueue($pdo, $logger))->recordHeartbeat('cron_gsc_outcomes', $meta);
    $logger->info('Nightly GSC outcome evaluation & weight calibration completed', $meta);
} catch (Throwable $e) {
    $logger->error('Cron gsc_outcomes failed', ['error' => $e->getMessage()]);
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    exit(1);
}

flock($lockHandle, LOCK_UN);
fclose($lockHandle);
exit(0);

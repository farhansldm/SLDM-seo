<?php

declare(strict_types=1);

/**
 * Nightly Agent Mistake Compiler Cron (03:00 AM UTC -> 0 3 * * *):
 *   php /home/cpanel_user/app_core/cron/train_agent.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/bootstrap.php';

use App\Core\Database;
use App\Core\Logger;
use App\LearningAgent\EmbeddingClient;
use App\LearningAgent\LearningTrainer;
use App\Queue\JobQueue;

$logsDir = defined('SLDM_LOGS_PATH') ? SLDM_LOGS_PATH : dirname(__DIR__, 2) . '/storage/logs';
if (!is_dir($logsDir)) {
    @mkdir($logsDir, 0750, true);
}

$lockHandle = @fopen($logsDir . DIRECTORY_SEPARATOR . 'train_agent.lock', 'c+');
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
    $trainer = new LearningTrainer(
        $pdo,
        $embeddings,
        (string) ($llmCfg['provider'] ?? 'gemini'),
        (string) ($llmCfg['api_key'] ?? ''),
        (string) ($llmCfg['model'] ?? 'gemini-4-hydrogen'),
        null,
        $logger
    );

    $summary = $trainer->processPendingFeedback(100);
    (new JobQueue($pdo, $logger))->recordHeartbeat('cron_train_agent', $summary);
    $logger->info('Nightly agent training run completed', $summary);
} catch (Throwable $e) {
    $logger->error('Cron train_agent failed', ['error' => $e->getMessage()]);
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    exit(1);
}

flock($lockHandle, LOCK_UN);
fclose($lockHandle);
exit(0);

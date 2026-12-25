<?php

declare(strict_types=1);

/**
 * Dynamic SSR OpenGraph & Meta Injector for white-label shareable audit URLs:
 *   /share/audit/{token}  ->  share.php?token={token}
 */

$appCoreDir = is_dir(__DIR__ . '/app_core')
    ? __DIR__ . '/app_core'
    : (is_dir(__DIR__ . '/../app_core')
        ? __DIR__ . '/../app_core'
        : dirname(__DIR__, 2) . '/app_core');

require_once $appCoreDir . '/bootstrap.php';

use App\Core\Database;
use App\Core\ShareRenderer;

$config = is_array($GLOBALS['sldm_config'] ?? null) ? $GLOBALS['sldm_config'] : [];
$dbCfg = is_array($config['db'] ?? null) ? $config['db'] : [];
$appCfg = is_array($config['app'] ?? null) ? $config['app'] : [];

$indexHtmlPath = __DIR__ . '/index.html';
$indexHtml = is_file($indexHtmlPath)
    ? (string) file_get_contents($indexHtmlPath)
    : '<!doctype html><html lang="en"><head><meta charset="UTF-8"><title>LemonBoard SEO Audit</title></head><body><div id="root"></div></body></html>';

$token = (string) ($_GET['token'] ?? '');
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = (string) ($_SERVER['HTTP_HOST'] ?? '');
$canonicalBase = (string) ($appCfg['url'] ?? $appCfg['base_url'] ?? ($host !== '' ? "{$scheme}://{$host}" : ''));

try {
    $pdo = Database::instance($dbCfg);
    $renderer = new ShareRenderer($pdo);
    $result = $renderer->renderAuditShareHtml($token, $indexHtml, $canonicalBase);
} catch (Throwable) {
    $result = [
        'statusCode' => 500,
        'html' => $indexHtml,
        'found' => false,
    ];
}

if (!headers_sent()) {
    http_response_code($result['statusCode']);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, max-age=0');
}

echo $result['html'];

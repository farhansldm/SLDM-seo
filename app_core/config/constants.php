<?php

declare(strict_types=1);

define('SLDM_ROOT_PATH', dirname(__DIR__, 2));
define('SLDM_APP_CORE_PATH', dirname(__DIR__));
define('SLDM_STORAGE_PATH', SLDM_ROOT_PATH . DIRECTORY_SEPARATOR . 'storage');
define('SLDM_EXPORTS_PATH', SLDM_STORAGE_PATH . DIRECTORY_SEPARATOR . 'exports');
define('SLDM_LOGS_PATH', SLDM_STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs');

// Bounded execution & CloudLinux worker budgets
define('SLDM_WORKER_MAX_SECONDS', 50.0);
define('SLDM_WORKER_MAX_MEMORY_BYTES', 180 * 1024 * 1024);
define('SLDM_STALE_LOCK_MINUTES', 10);

// Hardened crawler & DOM telemetry thresholds
define('SLDM_CRAWL_DEFAULT_MAX_PAGES', 100);
define('SLDM_CRAWL_CONNECT_TIMEOUT_SEC', 5);
define('SLDM_CRAWL_TIMEOUT_SEC', 10);
define('SLDM_CRAWL_MAX_BODY_BYTES', 5 * 1024 * 1024);
define('SLDM_CRAWL_MAX_REDIRECT_HOPS', 5);
define('SLDM_CRAWL_HOST_CONCURRENCY', 2);

define('SLDM_TITLE_MIN_PX', 280);
define('SLDM_TITLE_MAX_PX', 580);
define('SLDM_META_MIN_PX', 430);
define('SLDM_META_MAX_PX', 920);
define('SLDM_THIN_CONTENT_MIN_WORDS', 250);

// SSRF private, reserved, loopback, CGNAT, and metadata CIDR blocklists
define('SLDM_SSRF_BLOCKED_CIDRS', [
    '0.0.0.0/8',
    '10.0.0.0/8',
    '100.64.0.0/10',
    '127.0.0.0/8',
    '169.254.0.0/16',
    '172.16.0.0/12',
    '192.0.0.0/24',
    '192.168.0.0/16',
    '198.18.0.0/15',
    '224.0.0.0/4',
    '240.0.0.0/4',
    '::/128',
    '::1/128',
    'fc00::/7',
    'fe80::/10',
    'ff00::/8',
]);

<?php

declare(strict_types=1);

$appCoreDir = is_dir(dirname(__DIR__) . '/app_core')
    ? dirname(__DIR__) . '/app_core'
    : dirname(__DIR__, 2) . '/app_core';

require_once $appCoreDir . '/bootstrap.php';

use App\Core\AppFactory;
use App\Core\Database;
use App\Core\Request;

$config = is_array($GLOBALS['sldm_config'] ?? null) ? $GLOBALS['sldm_config'] : [];
$pdo = Database::instance(is_array($config['db'] ?? null) ? $config['db'] : []);

$router = AppFactory::createRouter($pdo, $config);
$response = $router->dispatch(Request::fromGlobals());
$response->emit();

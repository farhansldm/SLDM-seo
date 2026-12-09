<?php

declare(strict_types=1);

date_default_timezone_set('UTC');

$vendorAutoload = dirname(__DIR__, 2) . '/app_core/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

spl_autoload_register(static function (string $class): void {
    $map = [
        'App\\' => dirname(__DIR__, 2) . '/app_core/src/',
        'Tests\\' => __DIR__ . '/',
    ];
    foreach ($map as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            $file = $baseDir . $relative;
            if (is_file($file)) {
                require_once $file;
                return;
            }
        }
    }
});

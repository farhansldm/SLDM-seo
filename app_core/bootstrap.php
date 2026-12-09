<?php

declare(strict_types=1);

date_default_timezone_set('UTC');

require_once __DIR__ . '/config/constants.php';

$vendorAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'App\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
        $file = __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $relative . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

$envFile = __DIR__ . '/config/env.php';
$envFallback = __DIR__ . '/config/env.example.php';
$config = is_file($envFile) ? require $envFile : require $envFallback;

$GLOBALS['sldm_config'] = is_array($config) ? $config : [];

if (!function_exists('sldm_request_id')) {
    function sldm_request_id(): string
    {
        static $id = null;
        if ($id === null) {
            $id = 'req_' . bin2hex(random_bytes(8));
        }
        return $id;
    }
}

if (!function_exists('sldm_json_envelope')) {
    function sldm_json_envelope(bool $ok, mixed $data = null, ?array $error = null, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }
        echo json_encode([
            'ok' => $ok,
            'requestId' => sldm_request_id(),
            'data' => $data,
            'error' => $error,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}

set_exception_handler(static function (Throwable $e): never {
    $isDebug = (bool) ($GLOBALS['sldm_config']['app']['debug'] ?? false);
    $status = ($e->getCode() >= 400 && $e->getCode() < 600) ? (int) $e->getCode() : 500;
    sldm_json_envelope(false, null, [
        'code' => $status === 500 ? 'internal_error' : 'request_error',
        'message' => ($status < 500 || $isDebug) ? $e->getMessage() : 'Internal server error',
    ], $status);
});

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 500, $severity, $file, $line);
});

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
if (!is_file($envFile)) {
    error_log('SLDM: missing app_core/config/env.php');
    if (PHP_SAPI === 'cli') {
        exit(1);
    }
    sldm_config_unavailable();
}
$config = require $envFile;

function sldm_config_unavailable(): never
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "LemonBoard: service configuration incomplete. Check app_core/config/env.php.\n");
        exit(1);
    }
    http_response_code(503);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo '{"ok":false,"requestId":"startup","data":null,"error":{"code":"configuration_required","message":"Service configuration incomplete."}}';
    exit(1);
}

if (($config['app']['env'] ?? 'production') === 'production') {
    ini_set('display_errors', '0');
    $secret = $config['auth']['jwt_secret'] ?? '';
    $master = $config['app']['master_key'] ?? '';
    if (!is_string($secret) || strlen($secret) < 32 || str_starts_with($secret, 'replace-with')
        || !is_string($master) || strlen((string) base64_decode($master, true)) !== 32
        || ($config['app']['debug'] ?? false) || !($config['auth']['cookie_secure'] ?? true)
        || ($config['db']['password'] ?? '') === 'replace-with-strong-mysql-password') {
        error_log('SLDM: check production settings and credentials.');
        sldm_config_unavailable();
    }
}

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

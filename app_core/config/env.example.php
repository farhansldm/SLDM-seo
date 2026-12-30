<?php

declare(strict_types=1);

return [
    'app' => [
        'env' => 'production',
        'debug' => false,
        'url' => 'https://yourdomain.com',
        'cors_origin' => 'https://yourdomain.com',
        'master_key' => 'replace-with-32-byte-base64-secret-key',
    ],
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'cpanel_sldm_seo',
        'username' => 'cpanel_sldm_user',
        'password' => 'replace-with-strong-mysql-password',
        'charset' => 'utf8mb4',
    ],
    'auth' => [
        'jwt_secret' => 'replace-with-64-char-hmac-jwt-secret',
        'access_ttl_seconds' => 900,
        'refresh_ttl_days' => 30,
        'cookie_secure' => true,
    ],
    'telemetry' => [
        'dataforseo_login' => '',
        'dataforseo_password' => '',
        'google_psi_key' => '',
        'gsc_client_id' => '',
        'gsc_client_secret' => '',
    ],
    'llm' => [
        'provider' => 'gemini',
        'api_key' => '',
        'model' => 'gemini-3.6-flash',
        'embedding_model' => 'gemini-embedding-001',
        'timeout_seconds' => 30,
    ],
];

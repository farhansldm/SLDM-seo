<?php

declare(strict_types=1);

namespace App\Core;

final class Request
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $cookies
     */
    public function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $headers = [],
        private readonly array $query = [],
        private readonly array $body = [],
        private readonly array $cookies = [],
        private readonly string $ip = '127.0.0.1',
        private readonly string $userAgent = 'unknown',
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $rawRoute = (string) ($_GET['route'] ?? '');
        if ($rawRoute === '' && isset($_SERVER['REQUEST_URI'])) {
            $uriPath = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $rawRoute = preg_replace('#^.*/api(?:/v1)?#', '', $uriPath) ?? '';
        }
        $path = '/' . ltrim($rawRoute, '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        $headers = [];
        foreach ($_SERVER as $key => $val) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $val;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $rawBody = file_get_contents('php://input');
        $decoded = [];
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $parsed = json_decode($rawBody, true);
            if (!is_array($parsed) && json_last_error() !== JSON_ERROR_NONE) {
                throw new HttpException(400, 'invalid_json', 'Request body contains malformed JSON.');
            }
            $decoded = is_array($parsed) ? $parsed : [];
        }

        $cookies = [];
        foreach ($_COOKIE as $k => $v) {
            $cookies[(string) $k] = (string) $v;
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'), 0, 255);

        return new self($method, $path, $headers, $_GET, $decoded, $cookies, $ip, $userAgent);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function header(string $name, string $default = ''): string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if (preg_match('/^Bearer\s+(.+)$/i', trim($auth), $matches)) {
            return trim($matches[1]);
        }
        return null;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return $this->body;
    }

    public function cookie(string $name, ?string $default = null): ?string
    {
        return $this->cookies[$name] ?? $default;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    public function userAgent(): string
    {
        return $this->userAgent;
    }
}

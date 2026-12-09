<?php

declare(strict_types=1);

namespace App\Core;

final class Response
{
    /**
     * @param array<string, string> $headers
     * @param list<array<string, mixed>> $cookies
     */
    public function __construct(
        private readonly int $status,
        private readonly array $payload,
        private array $headers = [],
        private array $cookies = [],
        private readonly ?string $rawBody = null,
    ) {
        if ($this->rawBody === null) {
            $this->headers['Content-Type'] = 'application/json; charset=utf-8';
        }
        $this->headers['X-Content-Type-Options'] = 'nosniff';
    }

    public static function download(string $rawBody, string $contentType, string $filename, int $status = 200): self
    {
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($filename)) ?: 'export.bin';
        return new self(
            $status,
            [],
            [
                'Content-Type' => $contentType,
                'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
                'Content-Length' => (string) strlen($rawBody),
                'Cache-Control' => 'private, no-store, max-age=0',
            ],
            [],
            $rawBody
        );
    }

    public static function ok(mixed $data = null, int $status = 200, string $requestId = ''): self
    {
        return new self($status, [
            'ok' => true,
            'requestId' => $requestId !== '' ? $requestId : (function_exists('sldm_request_id') ? sldm_request_id() : Uuid::v4()),
            'data' => $data,
            'error' => null,
        ]);
    }

    /**
     * @param array<string, mixed>|null $details
     */
    public static function error(string $code, string $message, int $status = 400, ?array $details = null, string $requestId = ''): self
    {
        $error = [
            'code' => $code,
            'message' => $message,
        ];
        if ($details !== null) {
            $error['details'] = $details;
        }
        return new self($status, [
            'ok' => false,
            'requestId' => $requestId !== '' ? $requestId : (function_exists('sldm_request_id') ? sldm_request_id() : Uuid::v4()),
            'data' => null,
            'error' => $error,
        ]);
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    public function withCookie(
        string $name,
        string $value,
        int $expiresTimestamp,
        string $path = '/api/auth',
        bool $secure = true,
        bool $httpOnly = true,
        string $sameSite = 'Strict'
    ): self {
        $clone = clone $this;
        $clone->cookies[] = [
            'name' => $name,
            'value' => $value,
            'expires' => $expiresTimestamp,
            'path' => $path,
            'secure' => $secure,
            'httpOnly' => $httpOnly,
            'sameSite' => $sameSite,
        ];
        return $clone;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function cookies(): array
    {
        return $this->cookies;
    }

    public function rawBody(): ?string
    {
        return $this->rawBody;
    }

    public function emit(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            foreach ($this->cookies as $cookie) {
                setcookie((string) $cookie['name'], (string) $cookie['value'], [
                    'expires' => (int) $cookie['expires'],
                    'path' => (string) $cookie['path'],
                    'secure' => (bool) $cookie['secure'],
                    'httponly' => (bool) $cookie['httpOnly'],
                    'samesite' => (string) $cookie['sameSite'],
                ]);
            }
        }
        if ($this->status === 204) {
            return;
        }
        if ($this->rawBody !== null) {
            echo $this->rawBody;
            return;
        }
        echo json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

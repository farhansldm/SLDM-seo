<?php

declare(strict_types=1);

namespace App\Core;

final class Logger
{
    private const MAX_FILE_BYTES = 10485760;
    private const REDACTED_KEYS = ['password', 'passwordhash', 'token', 'refreshtoken', 'accesstoken', 'authorization', 'secret', 'apikey', 'cookie'];

    private string $logDir;

    public function __construct(?string $logDir = null)
    {
        $defaultDir = defined('SLDM_LOGS_PATH') ? SLDM_LOGS_PATH : dirname(__DIR__, 3) . '/storage/logs';
        $this->logDir = rtrim($logDir ?? $defaultDir, '/\\');
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = [], string $requestId = ''): void
    {
        $this->write('INFO', $message, $context, $requestId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = [], string $requestId = ''): void
    {
        $this->write('WARNING', $message, $context, $requestId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = [], string $requestId = ''): void
    {
        $this->write('ERROR', $message, $context, $requestId);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context, string $requestId): void
    {
        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0750, true);
        }

        $date = gmdate('Y-m-d');
        $file = $this->logDir . DIRECTORY_SEPARATOR . "app-{$date}.log";
        if (is_file($file) && (int) @filesize($file) >= self::MAX_FILE_BYTES) {
            $rotated = $this->logDir . DIRECTORY_SEPARATOR . "app-{$date}-" . gmdate('His') . '.log';
            @rename($file, $rotated);
        }

        $entry = [
            'ts' => gmdate('c'),
            'level' => $level,
            'requestId' => $requestId !== '' ? $requestId : (function_exists('sldm_request_id') ? sldm_request_id() : ''),
            'message' => $message,
            'context' => $this->redact($context),
        ];

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line !== false) {
            @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function redact(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $norm = strtolower(str_replace(['_', '-'], '', (string) $key));
            if (in_array($norm, self::REDACTED_KEYS, true)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }
            $clean[$key] = is_array($value) ? $this->redact($value) : $value;
        }
        return $clean;
    }
}

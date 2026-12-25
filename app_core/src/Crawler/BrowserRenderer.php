<?php

declare(strict_types=1);

namespace App\Crawler;

/**
 * Renders a public HTTPS SPA page in a local headless browser when explicitly enabled
 * via SLDM_ENABLE_BROWSER_RENDER=1. Disabled by default for shared cPanel hosting and
 * guarded against SSRF via SafeHttpClient pre-validation and Chromium host-resolver pinning.
 */
final class BrowserRenderer
{
    public function __construct(
        private readonly SafeHttpClient $http = new SafeHttpClient(),
        private readonly bool $enabled = false,
    ) {
    }

    public static function isEnabledFromEnv(): bool
    {
        $flag = strtolower(trim((string) getenv('SLDM_ENABLE_BROWSER_RENDER')));
        return in_array($flag, ['1', 'true', 'yes', 'on'], true);
    }

    public function render(string $url): ?string
    {
        if (!$this->enabled && !self::isEnabledFromEnv()) {
            return null;
        }

        $binary = $this->binary();
        if ($binary === null || !preg_match('#^https://#i', $url)) {
            return null;
        }

        try {
            $parsed = $this->http->validateUrl($url);
            $safeIps = $this->http->resolveSafeIps($parsed['host']);
        } catch (\Throwable) {
            return null;
        }

        $pinnedHost = $parsed['host'];
        $pinnedIp = $safeIps[0];
        if (!preg_match('/^[a-z0-9.-]+$/i', $pinnedHost) || filter_var($pinnedIp, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $profile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sldm-render-' . bin2hex(random_bytes(6));
        if (!mkdir($profile, 0700) && !is_dir($profile)) {
            return null;
        }

        // Pin target host to its pre-validated public IP and block all other DNS lookups
        // so JavaScript or HTTP redirects cannot reach localhost, RFC1918, or metadata IPs.
        $command = [
            $binary,
            '--headless=new',
            '--disable-gpu',
            '--no-first-run',
            '--disable-extensions',
            '--disable-background-networking',
            '--disable-sync',
            '--no-proxy-server',
            '--host-resolver-rules=MAP * ~NOTFOUND, MAP ' . $pinnedHost . ' ' . $pinnedIp,
            '--user-data-dir=' . $profile,
            '--virtual-time-budget=8000',
            '--dump-dom',
            $parsed['normalizedUrl'],
        ];

        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptor, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            $this->removeDir($profile);
            return null;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $html = '';
        $deadline = microtime(true) + 12;
        while (microtime(true) < $deadline) {
            $html .= (string) stream_get_contents($pipes[1]);
            if (strlen($html) > SafeHttpClient::DEFAULT_MAX_BODY_BYTES) {
                $html = '';
                break;
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $html .= (string) stream_get_contents($pipes[1]);
                break;
            }
            usleep(100000);
        }
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $this->removeDir($profile);

        $html = trim($html);
        return strlen($html) > 500 ? $html : null;
    }

    private function binary(): ?string
    {
        $configured = getenv('SLDM_BROWSER_PATH');
        $candidates = array_filter([
            is_string($configured) ? $configured : null,
            'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
            'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
            '/usr/bin/google-chrome',
            '/usr/bin/chromium',
            '/usr/bin/chromium-browser',
            '/usr/bin/microsoft-edge',
        ]);
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

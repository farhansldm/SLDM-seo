<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Core\Tls;
use RuntimeException;

final class SafeHttpClient
{
    public const DEFAULT_MAX_REDIRECTS = 5;
    public const DEFAULT_CONNECT_TIMEOUT_SEC = 5;
    public const DEFAULT_TIMEOUT_SEC = 10;
    public const DEFAULT_MAX_BODY_BYTES = 5242880; // 5 MB
    public const DEFAULT_HOST_CONCURRENCY = 2;
    public const USER_AGENT = 'LemonBoardBot/1.0 (+https://lemonboard.app/bot)';

    /** @var callable|null */
    private $dnsResolver;

    /** @var callable|null */
    private $transport;

    public function __construct(
        ?callable $dnsResolver = null,
        ?callable $transport = null,
        private readonly int $connectTimeoutSec = self::DEFAULT_CONNECT_TIMEOUT_SEC,
        private readonly int $timeoutSec = self::DEFAULT_TIMEOUT_SEC,
        private readonly int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        private readonly int $maxRedirects = self::DEFAULT_MAX_REDIRECTS,
    ) {
        $this->dnsResolver = $dnsResolver;
        $this->transport = $transport;
    }

    /**
     * Fetches a single URL safely with DNS pinning, SSRF CIDR filtering,
     * manual redirect validation (max 5 hops), 10s timeout, and 5 MB abort cap.
     *
     * @return array{
     *   url: string,
     *   finalUrl: string,
     *   statusCode: int,
     *   headers: array<string, string>,
     *   body: string,
     *   redirectHops: int,
     *   redirectChain: list<string>,
     *   loadTimeMs: int,
     *   resolvedIp: string
     * }
     */
    public function fetch(string $url): array
    {
        $currentUrl = $url;
        $visited = [];
        $chain = [];
        $totalElapsedMs = 0;

        for ($hop = 0; $hop <= $this->maxRedirects; $hop++) {
            $parsed = $this->validateUrl($currentUrl);
            $normalizedUrl = $parsed['normalizedUrl'];

            if (isset($visited[$normalizedUrl])) {
                throw new RuntimeException("Redirect loop detected at {$normalizedUrl}");
            }
            $visited[$normalizedUrl] = true;

            $ips = $this->resolveSafeIps($parsed['host']);
            $pinnedIp = $ips[0];
            $resolveEntry = $this->buildResolveEntry($parsed['host'], $parsed['port'], $pinnedIp);

            $startMs = microtime(true);
            $res = $this->performSingleHop([
                'url' => $normalizedUrl,
                'host' => $parsed['host'],
                'port' => $parsed['port'],
                'pinnedIp' => $pinnedIp,
                'resolveEntry' => $resolveEntry,
            ]);
            $totalElapsedMs += max(1, (int) round((microtime(true) - $startMs) * 1000));

            $body = (string) ($res['body'] ?? '');
            if (strlen($body) > $this->maxBodyBytes) {
                throw new RuntimeException(
                    "Response body exceeded maximum allowed size of {$this->maxBodyBytes} bytes"
                );
            }

            $statusCode = (int) ($res['statusCode'] ?? 0);
            $headers = $this->normalizeHeaders($res['headers'] ?? []);

            if (in_array($statusCode, [301, 302, 303, 307, 308], true) && isset($headers['location'])) {
                if ($hop >= $this->maxRedirects) {
                    throw new RuntimeException(
                        "Exceeded maximum redirect limit of {$this->maxRedirects} hops"
                    );
                }
                $nextUrl = $this->resolveRelativeUrl($normalizedUrl, $headers['location']);
                $chain[] = $normalizedUrl;
                $currentUrl = $nextUrl;
                continue;
            }

            return [
                'url' => $url,
                'finalUrl' => $normalizedUrl,
                'statusCode' => $statusCode,
                'headers' => $headers,
                'body' => $body,
                'redirectHops' => $hop,
                'redirectChain' => $chain,
                'loadTimeMs' => $totalElapsedMs,
                'resolvedIp' => $pinnedIp,
            ];
        }

        throw new RuntimeException("Exceeded maximum redirect limit of {$this->maxRedirects} hops");
    }

    /**
     * Crawls a batch of URLs using curl_multi capped at $maxConcurrencyPerHost per domain,
     * isolating per-URL failures so one hostile/broken URL cannot abort a batch.
     *
     * @param list<string> $urls
     * @return list<array<string, mixed>>
     */
    public function fetchBatch(
        array $urls,
        int $maxConcurrencyPerHost = self::DEFAULT_HOST_CONCURRENCY,
        float $crawlDelaySeconds = 0.0
    ): array {
        $cap = max(1, min(self::DEFAULT_HOST_CONCURRENCY, $maxConcurrencyPerHost));
        $results = [];

        // Use sequential host-throttled fetch when custom transport or delay is present
        if ($this->transport !== null || $crawlDelaySeconds > 0.0 || $cap === 1 || !function_exists('curl_multi_init')) {
            foreach ($urls as $idx => $targetUrl) {
                if ($idx > 0 && $crawlDelaySeconds > 0.0) {
                    usleep((int) min(5000000, round($crawlDelaySeconds * 1000000)));
                }
                $results[] = $this->fetchSafeResult($targetUrl);
            }
            return $results;
        }

        // Partition batch by host and dispatch via curl_multi in chunks of $cap per host
        /** @var array<string, list<string>> $byHost */
        $byHost = [];
        foreach ($urls as $targetUrl) {
            try {
                $parsed = $this->validateUrl($targetUrl);
                $byHost[$parsed['host']][] = $parsed['normalizedUrl'];
            } catch (\Throwable $e) {
                $results[] = [
                    'ok' => false,
                    'url' => $targetUrl,
                    'error' => $e->getMessage(),
                ];
            }
        }

        foreach ($byHost as $host => $hostUrls) {
            foreach (array_chunk($hostUrls, $cap) as $chunk) {
                foreach ($this->runCurlMultiChunk($chunk) as $entry) {
                    $results[] = $entry;
                }
            }
        }

        return $results;
    }

    /**
     * Fetches and parses /robots.txt for a validated root origin.
     *
     * @return array{found: bool, disallowAll: bool, crawlDelay: float, sitemaps: list<string>, rules: array{allow: list<string>, disallow: list<string>}}
     */
    public function fetchRobotsTxt(string $originUrl): array
    {
        $parsed = $this->validateUrl($originUrl);
        $robotsUrl = $parsed['scheme'] . '://' . $parsed['host']
            . (($parsed['port'] !== 80 && $parsed['port'] !== 443) ? ':' . $parsed['port'] : '')
            . '/robots.txt';

        try {
            $res = $this->fetch($robotsUrl);
            if ($res['statusCode'] >= 200 && $res['statusCode'] < 300) {
                $parsedRobots = self::parseRobotsTxt($res['body']);
                $parsedRobots['found'] = true;
                return $parsedRobots;
            }
        } catch (\Throwable $e) {
            // If SSRF-blocked, rethrow security error rather than swallowing
            if (str_contains(strtolower($e->getMessage()), 'ssrf') || str_contains(strtolower($e->getMessage()), 'blocked')) {
                throw $e;
            }
        }

        return [
            'found' => false,
            'disallowAll' => false,
            'crawlDelay' => 0.0,
            'sitemaps' => [],
            'rules' => ['allow' => [], 'disallow' => []],
        ];
    }

    /**
     * Parses robots.txt content supporting User-agent grouping, Disallow, Allow, Crawl-delay, and Sitemap.
     *
     * @return array{found: bool, disallowAll: bool, crawlDelay: float, sitemaps: list<string>, rules: array{allow: list<string>, disallow: list<string>}}
     */
    public static function parseRobotsTxt(string $content): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $specificRules = ['allow' => [], 'disallow' => [], 'crawlDelay' => 0.0];
        $wildcardRules = ['allow' => [], 'disallow' => [], 'crawlDelay' => 0.0];
        $sitemaps = [];

        $currentAgents = [];
        $seenDirectiveInBlock = false;

        foreach ($lines as $rawLine) {
            $line = trim((string) (preg_replace('/#.*$/', '', $rawLine) ?? ''));
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }

            [$fieldRaw, $valueRaw] = explode(':', $line, 2);
            $field = strtolower(trim($fieldRaw));
            $value = trim($valueRaw);

            if ($field === 'sitemap' && $value !== '') {
                $sitemaps[] = $value;
                continue;
            }

            if ($field === 'user-agent') {
                if ($seenDirectiveInBlock) {
                    $currentAgents = [];
                    $seenDirectiveInBlock = false;
                }
                $currentAgents[] = strtolower($value);
                continue;
            }

            $seenDirectiveInBlock = true;
            $matchesBot = false;
            $matchesWildcard = false;
            foreach ($currentAgents as $agent) {
                if (str_contains($agent, 'sldmbot')) {
                    $matchesBot = true;
                } elseif ($agent === '*') {
                    $matchesWildcard = true;
                }
            }

            if (!$matchesBot && !$matchesWildcard) {
                continue;
            }

            if ($field === 'disallow' && $value !== '') {
                if ($matchesBot) {
                    $specificRules['disallow'][] = $value;
                }
                if ($matchesWildcard) {
                    $wildcardRules['disallow'][] = $value;
                }
            } elseif ($field === 'allow' && $value !== '') {
                if ($matchesBot) {
                    $specificRules['allow'][] = $value;
                }
                if ($matchesWildcard) {
                    $wildcardRules['allow'][] = $value;
                }
            } elseif ($field === 'crawl-delay' && is_numeric($value)) {
                $delay = max(0.0, min(10.0, (float) $value));
                if ($matchesBot) {
                    $specificRules['crawlDelay'] = $delay;
                }
                if ($matchesWildcard) {
                    $wildcardRules['crawlDelay'] = $delay;
                }
            }
        }

        $hasSpecific = $specificRules['allow'] !== [] || $specificRules['disallow'] !== [];
        $active = $hasSpecific ? $specificRules : $wildcardRules;
        $disallowAll = in_array('/', $active['disallow'], true) && !in_array('/', $active['allow'], true);

        return [
            'found' => true,
            'disallowAll' => $disallowAll,
            'crawlDelay' => (float) $active['crawlDelay'],
            'sitemaps' => array_values(array_unique($sitemaps)),
            'rules' => [
                'allow' => array_values(array_unique($active['allow'])),
                'disallow' => array_values(array_unique($active['disallow'])),
            ],
        ];
    }

    /**
     * Checks whether a given URL path is allowed by parsed robots rules (longest match wins).
     *
     * @param array{allow: list<string>, disallow: list<string>} $rules
     */
    public static function isPathAllowed(string $pathWithQuery, array $rules): bool
    {
        $path = $pathWithQuery === '' ? '/' : $pathWithQuery;
        $bestAllow = -1;
        $bestDisallow = -1;

        foreach ($rules['allow'] as $pattern) {
            if (self::robotsPatternMatches($path, $pattern)) {
                $bestAllow = max($bestAllow, strlen($pattern));
            }
        }
        foreach ($rules['disallow'] as $pattern) {
            if (self::robotsPatternMatches($path, $pattern)) {
                $bestDisallow = max($bestDisallow, strlen($pattern));
            }
        }

        if ($bestDisallow < 0) {
            return true;
        }
        return $bestAllow >= $bestDisallow;
    }

    /**
     * Validates scheme (HTTP/HTTPS only), absence of credentials, allowed ports (80/443), and host presence.
     *
     * @return array{scheme: string, host: string, port: int, normalizedUrl: string}
     */
    public function validateUrl(string $rawUrl): array
    {
        $clean = trim($rawUrl);
        if ($clean === '' || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
            throw new RuntimeException('Invalid or empty crawl URL.');
        }

        $parts = parse_url($clean);
        if (!is_array($parts)) {
            throw new RuntimeException("Malformed URL rejected: {$clean}");
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException("Blocked unsafe URL scheme '{$scheme}' (only http/https permitted).");
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Blocked URL containing embedded credentials.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || preg_match('/\s/', $host) === 1) {
            throw new RuntimeException('URL is missing a valid hostname.');
        }

        if (in_array($host, ['localhost', 'localhost.localdomain', 'metadata.google.internal'], true) || str_ends_with($host, '.internal')) {
            throw new RuntimeException("SSRF guard blocked internal hostname '{$host}'.");
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, [80, 443], true)) {
            throw new RuntimeException("SSRF guard blocked non-standard port {$port}.");
        }

        // Handle literal IPv4/IPv6/decimal/hex/octal IP hosts directly before DNS
        $normalizedLiteralIp = $this->tryParseLiteralIp($host);
        if ($normalizedLiteralIp !== null) {
            $this->assertPublicIp($normalizedLiteralIp);
        }

        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        $displayHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $portSuffix = $port !== $defaultPort ? ':' . $port : '';

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'normalizedUrl' => "{$scheme}://{$displayHost}{$portSuffix}{$path}{$query}",
        ];
    }

    /**
     * Resolves A and AAAA records and fails closed if any resolved IP is private, loopback, link-local, or metadata.
     *
     * @return list<string>
     */
    public function resolveSafeIps(string $host): array
    {
        $literal = $this->tryParseLiteralIp($host);
        if ($literal !== null) {
            $this->assertPublicIp($literal);
            return [$literal];
        }

        $ips = [];
        if ($this->dnsResolver !== null) {
            $resolved = ($this->dnsResolver)($host);
            if (is_array($resolved)) {
                foreach ($resolved as $ip) {
                    if (is_string($ip) && trim($ip) !== '') {
                        $ips[] = trim($ip);
                    }
                }
            }
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $rec) {
                    if (isset($rec['ip']) && is_string($rec['ip'])) {
                        $ips[] = $rec['ip'];
                    } elseif (isset($rec['ipv6']) && is_string($rec['ipv6'])) {
                        $ips[] = $rec['ipv6'];
                    }
                }
            }
            if ($ips === []) {
                $v4List = @gethostbynamel($host);
                if (is_array($v4List)) {
                    $ips = $v4List;
                }
            }
        }

        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            throw new RuntimeException("DNS resolution failed for host '{$host}'.");
        }

        foreach ($ips as $ip) {
            $parsedIp = $this->tryParseLiteralIp($ip) ?? $ip;
            $this->assertPublicIp($parsedIp);
        }

        return $ips;
    }

    public function assertPublicIp(string $ip): void
    {
        if (!$this->isPublicIp($ip)) {
            throw new RuntimeException("SSRF guard blocked private/loopback/metadata IP address: {$ip}");
        }
    }

    public function isPublicIp(string $ip): bool
    {
        $clean = trim($ip, '[]');
        if ($clean === '' || @inet_pton($clean) === false) {
            return false;
        }

        // Unwrap IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:1)
        $binary = @inet_pton($clean);
        if ($binary !== false && strlen($binary) === 16) {
            $v4Prefix = str_repeat("\x00", 10) . "\xff\xff";
            if (substr($binary, 0, 12) === $v4Prefix) {
                $mappedV4 = @inet_ntop(substr($binary, 12, 4));
                if (is_string($mappedV4)) {
                    return $this->isPublicIp($mappedV4);
                }
                return false;
            }
        }

        $blockedCidrs = defined('SLDM_SSRF_BLOCKED_CIDRS')
            ? SLDM_SSRF_BLOCKED_CIDRS
            : [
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
            ];

        foreach ($blockedCidrs as $cidr) {
            if ($this->ipInCidr($clean, $cidr)) {
                return false;
            }
        }

        return filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public function buildResolveEntry(string $host, int $port, string $ip): string
    {
        $formattedIp = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        return "{$host}:{$port}:{$formattedIp}";
    }

    /**
     * Resolves a relative or root-relative URL against a validated base URL.
     */
    public function resolveRelativeUrl(string $baseUrl, string $location): string
    {
        $target = trim($location);
        if ($target === '') {
            throw new RuntimeException('Empty redirect Location header.');
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1 || str_starts_with($target, '//')) {
            if (str_starts_with($target, '//')) {
                $baseScheme = (string) parse_url($baseUrl, PHP_URL_SCHEME);
                return ($baseScheme !== '' ? $baseScheme : 'https') . ':' . $target;
            }
            return $target;
        }

        $baseParts = parse_url($baseUrl);
        $scheme = (string) ($baseParts['scheme'] ?? 'https');
        $host = (string) ($baseParts['host'] ?? '');
        $port = isset($baseParts['port']) ? ':' . (int) $baseParts['port'] : '';
        $origin = "{$scheme}://{$host}{$port}";

        if (str_starts_with($target, '/')) {
            return $origin . $target;
        }
        if (str_starts_with($target, '?')) {
            $basePath = (string) ($baseParts['path'] ?? '/');
            return $origin . $basePath . $target;
        }

        $basePath = (string) ($baseParts['path'] ?? '/');
        $dir = preg_replace('#/[^/]*$#', '/', $basePath) ?? '/';
        return $origin . $dir . $target;
    }

    /**
     * @param array{url: string, host: string, port: int, pinnedIp: string, resolveEntry: string} $req
     * @return array{statusCode: int, headers: array<string, string>, body: string}
     */
    private function performSingleHop(array $req): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($req, $this->maxBodyBytes);
        }

        $ch = $this->createCurlHandle($req);
        $rawBody = '';
        $respHeaders = [];
        $abortedSize = false;

        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, string $headerLine) use (&$respHeaders): int {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $len;
        });

        $maxBytes = $this->maxBodyBytes;
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($curl, string $chunk) use (&$rawBody, &$abortedSize, $maxBytes): int {
            $nextLen = strlen($rawBody) + strlen($chunk);
            if ($nextLen > $maxBytes) {
                $abortedSize = true;
                return 0; // Immediate cURL write abort
            }
            $rawBody .= $chunk;
            return strlen($chunk);
        });

        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, static function ($resource, float $dlTotal, float $dlNow) use (&$abortedSize, $maxBytes): int {
            if ($dlTotal > $maxBytes || $dlNow > $maxBytes) {
                $abortedSize = true;
                return 1; // Immediate abort
            }
            return 0;
        });

        $ok = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($abortedSize) {
            throw new RuntimeException("Response body exceeded maximum allowed size of {$this->maxBodyBytes} bytes");
        }
        if ($ok === false) {
            throw new RuntimeException('HTTP fetch error: ' . ($err !== '' ? $err : 'unknown cURL failure'));
        }

        return [
            'statusCode' => $statusCode,
            'headers' => $respHeaders,
            'body' => $rawBody,
        ];
    }

    /**
     * @param list<string> $urls
     * @return list<array<string, mixed>>
     */
    private function runCurlMultiChunk(array $urls): array
    {
        $mh = curl_multi_init();
        $handles = [];

        foreach ($urls as $index => $url) {
            try {
                $parsed = $this->validateUrl($url);
                $ips = $this->resolveSafeIps($parsed['host']);
                $pinnedIp = $ips[0];
                $resolveEntry = $this->buildResolveEntry($parsed['host'], $parsed['port'], $pinnedIp);

                $ch = $this->createCurlHandle([
                    'url' => $parsed['normalizedUrl'],
                    'host' => $parsed['host'],
                    'port' => $parsed['port'],
                    'pinnedIp' => $pinnedIp,
                    'resolveEntry' => $resolveEntry,
                ]);

                $state = [
                    'url' => $parsed['normalizedUrl'],
                    'headers' => [],
                    'body' => '',
                    'abortedSize' => false,
                    'startTime' => microtime(true),
                    'resolvedIp' => $pinnedIp,
                ];

                curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, string $headerLine) use (&$state): int {
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $state['headers'][strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($headerLine);
                });

                $maxBytes = $this->maxBodyBytes;
                curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($curl, string $chunk) use (&$state, $maxBytes): int {
                    if (strlen($state['body']) + strlen($chunk) > $maxBytes) {
                        $state['abortedSize'] = true;
                        return 0;
                    }
                    $state['body'] .= $chunk;
                    return strlen($chunk);
                });

                curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, static function ($res, float $dlTotal, float $dlNow) use (&$state, $maxBytes): int {
                    if ($dlTotal > $maxBytes || $dlNow > $maxBytes) {
                        $state['abortedSize'] = true;
                        return 1;
                    }
                    return 0;
                });

                curl_multi_add_handle($mh, $ch);
                $handles[$index] = ['ch' => $ch, 'state' => &$state];
                unset($state);
            } catch (\Throwable $e) {
                $handles[$index] = ['error' => $e->getMessage(), 'url' => $url];
            }
        }

        $active = null;
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $item) {
            if (isset($item['error'])) {
                $results[] = ['ok' => false, 'url' => $item['url'], 'error' => $item['error']];
                continue;
            }
            $ch = $item['ch'];
            $state = $item['state'];
            $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            if ($state['abortedSize']) {
                $results[] = [
                    'ok' => false,
                    'url' => $state['url'],
                    'error' => "Response body exceeded maximum allowed size of {$this->maxBodyBytes} bytes",
                ];
                continue;
            }
            if ($err !== '') {
                $results[] = ['ok' => false, 'url' => $state['url'], 'error' => $err];
                continue;
            }

            // If this page redirected on initial GET, hand off to safe single-URL fetch (validates every hop cleanly)
            if (in_array($statusCode, [301, 302, 303, 307, 308], true) && isset($state['headers']['location'])) {
                $results[] = $this->fetchSafeResult($state['url']);
                continue;
            }

            $results[] = [
                'ok' => true,
                'url' => $state['url'],
                'finalUrl' => $state['url'],
                'statusCode' => $statusCode,
                'headers' => $state['headers'],
                'body' => $state['body'],
                'redirectHops' => 0,
                'redirectChain' => [],
                'loadTimeMs' => max(1, (int) round((microtime(true) - $state['startTime']) * 1000)),
                'resolvedIp' => $state['resolvedIp'],
            ];
        }

        curl_multi_close($mh);
        return $results;
    }

    /**
     * @param array{url: string, host: string, port: int, pinnedIp: string, resolveEntry: string} $req
     * @return \CurlHandle
     */
    private function createCurlHandle(array $req)
    {
        $ch = curl_init($req['url']);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL handle.');
        }

        $opts = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => 0,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSec,
            CURLOPT_TIMEOUT => $this->timeoutSec,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_ENCODING => '', // Accept gzip/deflate cleanly
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$req['resolveEntry']],
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: en-AU,en;q=0.9',
            ],
        ];
        curl_setopt_array($ch, $opts);
        Tls::apply($ch);
        return $ch;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchSafeResult(string $url): array
    {
        try {
            return ['ok' => true] + $this->fetch($url);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'url' => $url,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param array<mixed, mixed> $headers
     * @return array<string, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $clean = [];
        foreach ($headers as $k => $v) {
            $clean[strtolower(trim((string) $k))] = trim((string) $v);
        }
        return $clean;
    }

    private function tryParseLiteralIp(string $host): ?string
    {
        $clean = trim($host, '[]');
        if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
            return $clean;
        }

        // Catch decimal integer IPv4 (e.g. 2130706433 -> 127.0.0.1) or hex (0x7f000001)
        if (preg_match('/^(0x[0-9a-f]+|\d+)$/i', $clean) === 1) {
            $val = str_starts_with(strtolower($clean), '0x') ? hexdec(substr($clean, 2)) : (float) $clean;
            if ($val >= 0 && $val <= 4294967295) {
                $long = long2ip((int) $val);
                if (is_string($long)) {
                    return $long;
                }
            }
        }

        // Catch octal/mixed dotted notation resolved by ip2long() on some platforms
        if (preg_match('/^[0-9a-fx]+\.[0-9a-fx.]+$/i', $clean) === 1) {
            $longVal = ip2long($clean);
            if ($longVal !== false) {
                return long2ip($longVal);
            }
        }

        return null;
    }

    private function ipInCidr(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return false;
        }
        [$subnet, $prefixStr] = explode('/', $cidr, 2);
        $prefix = (int) $prefixStr;

        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }

        $totalBits = strlen($ipBin) * 8;
        if ($prefix < 0 || $prefix > $totalBits) {
            return false;
        }

        $fullBytes = intdiv($prefix, 8);
        $remainderBits = $prefix % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subBin, 0, $fullBytes)) {
            return false;
        }
        if ($remainderBits > 0) {
            $mask = (0xFF << (8 - $remainderBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subBin[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    private static function robotsPatternMatches(string $path, string $pattern): bool
    {
        if ($pattern === '') {
            return false;
        }
        $anchoredEnd = str_ends_with($pattern, '$');
        $core = $anchoredEnd ? substr($pattern, 0, -1) : $pattern;
        $quoted = preg_quote($core, '#');
        $regex = '#^' . str_replace('\*', '.*', $quoted) . ($anchoredEnd ? '$' : '') . '#';
        return preg_match($regex, $path) === 1;
    }
}

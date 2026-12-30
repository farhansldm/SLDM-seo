<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Core\HttpException;
use App\Crawler\SafeHttpClient;
use RuntimeException;

final class PsiClient
{
    public const PSI_ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    /** @var callable|null */
    private $transport;

    public function __construct(
        private readonly string $apiKey = '',
        private readonly SafeHttpClient $httpGuard = new SafeHttpClient(),
        ?callable $transport = null,
    ) {
        $this->transport = $transport;
    }

    private const PSI_CACHE_TTL_SECONDS = 21600; // 6 hours

    /**
     * Queries Google PageSpeed Insights v5 for a URL across requested strategies ('mobile', 'desktop').
     * Caches successful results on disk (outside public_html) for 6 hours to conserve daily API quota.
     *
     * @param list<string> $strategies
     * @return array<string, mixed>
     */
    public function analyzeUrl(string $url, array $strategies = ['mobile', 'desktop']): array
    {
        $validated = $this->httpGuard->validateUrl($url);
        if ($this->transport === null) {
            $this->httpGuard->resolveSafeIps($validated['host']);
        }

        $targetUrl = $validated['normalizedUrl'];
        $cleanStrategies = [];
        foreach ($strategies as $s) {
            $sLower = strtolower(trim($s));
            if (in_array($sLower, ['mobile', 'desktop'], true)) {
                $cleanStrategies[] = $sLower;
            }
        }
        if ($cleanStrategies === []) {
            $cleanStrategies = ['mobile'];
        }

        $results = [];
        foreach (array_values(array_unique($cleanStrategies)) as $strategy) {
            $cached = $this->transport === null ? $this->readCache($targetUrl, $strategy) : null;
            if ($cached !== null) {
                $results[$strategy] = $cached;
                continue;
            }
            $fresh = $this->runStrategy($targetUrl, $strategy);
            if ($this->transport === null) {
                $this->writeCache($targetUrl, $strategy, $fresh);
            }
            $results[$strategy] = $fresh;
        }

        return [
            'url' => $targetUrl,
            'analyzedAt' => gmdate('c'),
            'strategies' => $results,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runStrategy(string $targetUrl, string $strategy): array
    {
        $query = http_build_query([
            'url' => $targetUrl,
            'strategy' => $strategy,
        ]);
        $categories = '&category=performance&category=seo&category=accessibility&category=best-practices';
        $keyPart = $this->apiKey !== '' ? '&key=' . rawurlencode($this->apiKey) : '';
        $endpoint = self::PSI_ENDPOINT . '?' . $query . $categories . $keyPart;

        $json = $this->transport !== null
            ? ($this->transport)($endpoint, $strategy, $targetUrl)
            : $this->executeCurlGet($endpoint);

        $lighthouse = is_array($json['lighthouseResult'] ?? null) ? $json['lighthouseResult'] : [];
        $categoriesRes = is_array($lighthouse['categories'] ?? null) ? $lighthouse['categories'] : [];
        $audits = is_array($lighthouse['audits'] ?? null) ? $lighthouse['audits'] : [];
        $crux = is_array($json['loadingExperience'] ?? null) ? $json['loadingExperience'] : [];
        $cruxMetrics = is_array($crux['metrics'] ?? null) ? $crux['metrics'] : [];

        $scorePct = static fn (array $cats, string $key): ?int =>
            isset($cats[$key]['score']) && is_numeric($cats[$key]['score'])
                ? (int) round((float) $cats[$key]['score'] * 100)
                : null;

        $clsRaw = $cruxMetrics['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'] ?? null;
        $clsNormalized = is_numeric($clsRaw) ? round(((float) $clsRaw) / 100.0, 3) : null;

        $opportunities = [];
        foreach ($audits as $id => $audit) {
            if (!is_array($audit)) {
                continue;
            }
            $score = $audit['score'] ?? 1;
            $detailsType = $audit['details']['type'] ?? '';
            if (is_numeric($score) && (float) $score < 0.9 && $detailsType === 'opportunity') {
                $opportunities[] = [
                    'id' => (string) $id,
                    'title' => (string) ($audit['title'] ?? $id),
                    'savingsMs' => (int) round((float) ($audit['details']['overallSavingsMs'] ?? 0)),
                    'savingsBytes' => (int) ($audit['details']['overallSavingsBytes'] ?? 0),
                ];
            }
        }
        usort($opportunities, static fn (array $a, array $b): int => $b['savingsMs'] <=> $a['savingsMs']);

        return [
            'strategy' => $strategy,
            'crux' => [
                'overallCategory' => (string) ($crux['overall_category'] ?? 'NONE'),
                'lcpMs' => isset($cruxMetrics['LARGEST_CONTENTFUL_PAINT_MS']['percentile'])
                    ? (int) $cruxMetrics['LARGEST_CONTENTFUL_PAINT_MS']['percentile']
                    : null,
                'inpMs' => isset($cruxMetrics['INTERACTION_TO_NEXT_PAINT']['percentile'])
                    ? (int) $cruxMetrics['INTERACTION_TO_NEXT_PAINT']['percentile']
                    : null,
                'cls' => $clsNormalized,
            ],
            'lighthouse' => [
                'performanceScore' => $scorePct($categoriesRes, 'performance'),
                'seoScore' => $scorePct($categoriesRes, 'seo'),
                'accessibilityScore' => $scorePct($categoriesRes, 'accessibility'),
                'bestPracticesScore' => $scorePct($categoriesRes, 'best-practices'),
                'fcpMs' => isset($audits['first-contentful-paint']['numericValue'])
                    ? (int) round((float) $audits['first-contentful-paint']['numericValue'])
                    : null,
                'lcpMs' => isset($audits['largest-contentful-paint']['numericValue'])
                    ? (int) round((float) $audits['largest-contentful-paint']['numericValue'])
                    : null,
                'tbtMs' => isset($audits['total-blocking-time']['numericValue'])
                    ? (int) round((float) $audits['total-blocking-time']['numericValue'])
                    : null,
                'cls' => isset($audits['cumulative-layout-shift']['numericValue'])
                    ? round((float) $audits['cumulative-layout-shift']['numericValue'], 3)
                    : null,
            ],
            'opportunities' => array_slice($opportunities, 0, 8),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function executeCurlGet(string $url): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for PageSpeed Insights v5.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        \App\Core\Tls::apply($ch);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw)) {
            throw new HttpException(502, 'psi_network_error', 'PageSpeed Insights request failed: ' . $err);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new HttpException(502, 'psi_invalid_response', "PSI returned non-JSON HTTP {$status}.");
        }
        if ($status >= 400) {
            $msg = (string) ($decoded['error']['message'] ?? "PSI HTTP {$status}");
            $errStatus = strtoupper((string) ($decoded['error']['status'] ?? ''));
            if ($status === 429 || $errStatus === 'RESOURCE_EXHAUSTED' || stripos($msg, 'quota') !== false) {
                throw new HttpException(
                    429,
                    'psi_quota_exceeded',
                    'Google PageSpeed Insights daily quota reached. Add your own google_psi_key in app_core/config/env.php (25,000 free requests/day) or try again later.'
                );
            }
            throw new HttpException(502, 'psi_api_error', $msg);
        }
        return $decoded;
    }

    private function cachePath(string $targetUrl, string $strategy): ?string
    {
        $base = defined('SLDM_LOGS_PATH') ? dirname((string) SLDM_LOGS_PATH) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'psi' : '';
        if ($base === '') {
            return null;
        }
        if (!is_dir($base)) {
            @mkdir($base, 0750, true);
        }
        if (!is_dir($base) || !is_writable($base)) {
            return null;
        }
        return $base . DIRECTORY_SEPARATOR . hash('sha256', strtolower($targetUrl) . '|' . $strategy) . '.json';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readCache(string $targetUrl, string $strategy): ?array
    {
        $path = $this->cachePath($targetUrl, $strategy);
        if ($path === null || !is_file($path)) {
            return null;
        }
        if ((time() - (int) filemtime($path)) > self::PSI_CACHE_TTL_SECONDS) {
            @unlink($path);
            return null;
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeCache(string $targetUrl, string $strategy, array $data): void
    {
        $path = $this->cachePath($targetUrl, $strategy);
        if ($path === null) {
            return;
        }
        @file_put_contents($path, (string) json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}

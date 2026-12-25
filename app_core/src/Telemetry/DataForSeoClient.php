<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Core\HttpException;
use App\Core\Logger;
use PDO;
use RuntimeException;

final class DataForSeoClient
{
    public const DEFAULT_BASE_URL = 'https://api.dataforseo.com/v3';
    public const CACHE_TTL_DAYS = 30;

    /** @var callable|null */
    private $transport;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $login = '',
        private readonly string $password = '',
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly KdCalculator $kdCalculator = new KdCalculator(),
        ?callable $transport = null,
        private readonly ?Logger $logger = null,
    ) {
        $this->transport = $transport;
    }

    public static function normalizeKeyword(string $keyword): string
    {
        $decoded = html_entity_decode($keyword, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $clean = strtolower(trim($decoded));
        return (string) (preg_replace('/\s+/u', ' ', $clean) ?? '');
    }

    public static function buildCacheKey(string $keyword, int $locationCode, string $languageCode): string
    {
        $normKw = self::normalizeKeyword($keyword);
        $lang = strtolower(trim($languageCode));
        return hash('sha256', "{$normKw}|{$locationCode}|{$lang}");
    }

    /**
     * Reads a non-expired keyword telemetry snapshot from keyword_metrics_cache.
     *
     * @return array<string, mixed>|null
     */
    public function getCachedKeyword(string $keyword, int $locationCode, string $languageCode): ?array
    {
        $cacheKey = self::buildCacheKey($keyword, $locationCode, $languageCode);
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'SELECT cache_key, keyword_normalized, location_code, language_code, search_volume,
                    cpc, competition, kd_score, intent_label, monthly_trends_json,
                    top_serp_snapshot_json, source_provider, fetched_at, expires_at
             FROM keyword_metrics_cache
             WHERE cache_key = :cache_key AND expires_at > :now
             LIMIT 1'
        );
        $stmt->execute(['cache_key' => $cacheKey, 'now' => $now]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }

        $trends = is_string($row['monthly_trends_json'] ?? null)
            ? json_decode($row['monthly_trends_json'], true)
            : [];
        $serp = is_string($row['top_serp_snapshot_json'] ?? null)
            ? json_decode($row['top_serp_snapshot_json'], true)
            : [];

        return [
            'cacheKey' => (string) $row['cache_key'],
            'keyword' => (string) $row['keyword_normalized'],
            'locationCode' => (int) $row['location_code'],
            'languageCode' => (string) $row['language_code'],
            'searchVolume' => (int) $row['search_volume'],
            'cpc' => round((float) $row['cpc'], 4),
            'competition' => $row['competition'] !== null ? round((float) $row['competition'], 4) : null,
            'kdScore' => (int) $row['kd_score'],
            'intent' => (string) $row['intent_label'],
            'monthlyTrends' => is_array($trends) ? $trends : [],
            'topSerp' => is_array($serp) ? $serp : [],
            'sourceProvider' => (string) $row['source_provider'],
            'fetchedAt' => (string) $row['fetched_at'],
            'expiresAt' => (string) $row['expires_at'],
            'cacheHit' => true,
        ];
    }

    /**
     * Researches keywords with automatic 30-day MySQL read-through caching.
     *
     * @param list<string> $keywords
     * @return array{
     *   keywords: list<array<string, mixed>>,
     *   cacheHits: int,
     *   apiCalls: int
     * }
     */
    public function researchKeywords(
        array $keywords,
        int $locationCode = 2036,
        string $languageCode = 'en',
        bool $includeLiveSerp = true
    ): array {
        $normalizedList = [];
        $seen = [];
        foreach ($keywords as $kw) {
            $norm = self::normalizeKeyword((string) $kw);
            if ($norm !== '' && !isset($seen[$norm])) {
                $seen[$norm] = true;
                $normalizedList[] = $norm;
            }
        }

        $resultsByKw = [];
        $misses = [];
        $cacheHits = 0;

        foreach ($normalizedList as $normKw) {
            $cached = $this->getCachedKeyword($normKw, $locationCode, $languageCode);
            if ($cached !== null) {
                $resultsByKw[$normKw] = $cached;
                $cacheHits++;
            } else {
                $misses[] = $normKw;
            }
        }

        $apiCalls = 0;
        if ($misses !== []) {
            $volumeMap = $this->fetchSearchVolumes($misses, $locationCode, $languageCode);
            $apiCalls++;

            foreach ($misses as $normKw) {
                $volData = $volumeMap[$normKw] ?? [
                    'searchVolume' => 0,
                    'cpc' => 0.0,
                    'competition' => null,
                    'monthlyTrends' => [],
                ];

                $serpItems = [];
                if ($includeLiveSerp) {
                    $serpItems = $this->fetchLiveOrganicSerp($normKw, $locationCode, $languageCode);
                    $apiCalls++;
                }

                $kdResult = $this->kdCalculator->calculate($normKw, $serpItems);
                $intentResult = $this->kdCalculator->classifyIntent($normKw, $serpItems);

                $record = [
                    'keyword' => $normKw,
                    'locationCode' => $locationCode,
                    'languageCode' => $languageCode,
                    'searchVolume' => $volData['searchVolume'],
                    'cpc' => $volData['cpc'],
                    'competition' => $volData['competition'],
                    'kdScore' => $kdResult['kdScore'],
                    'kdBreakdown' => $kdResult['breakdown'],
                    'intent' => $intentResult['intent'],
                    'monthlyTrends' => $volData['monthlyTrends'],
                    'topSerp' => $serpItems,
                    'sourceProvider' => 'dataforseo',
                    'cacheHit' => false,
                ];

                $persisted = $this->upsertCache($record);
                $resultsByKw[$normKw] = $persisted + [
                    'kdBreakdown' => $kdResult['breakdown'],
                    'cacheHit' => false,
                ];
            }
        }

        $ordered = [];
        foreach ($normalizedList as $normKw) {
            if (isset($resultsByKw[$normKw])) {
                $ordered[] = $resultsByKw[$normKw];
            }
        }

        return [
            'keywords' => $ordered,
            'cacheHits' => $cacheHits,
            'apiCalls' => $apiCalls,
        ];
    }

    /**
     * Fetches related keyword ideas for a seed term via DataForSEO Labs (with Google Ads fallback)
     * and caches each returned idea into keyword_metrics_cache.
     *
     * @return array{seed: string, locationCode: int, languageCode: string, ideas: list<array<string, mixed>>, apiCalls: int}
     */
    public function getKeywordIdeas(
        string $seedKeyword,
        int $locationCode = 2036,
        string $languageCode = 'en',
        int $limit = 30
    ): array {
        $normSeed = self::normalizeKeyword($seedKeyword);
        $safeLimit = max(1, min(100, $limit));
        $langCode = strtolower(trim($languageCode));

        $payload = [[
            'keywords' => [$normSeed],
            'location_code' => $locationCode,
            'language_code' => $langCode,
            'limit' => $safeLimit,
        ]];

        $raw = $this->post('/dataforseo_labs/google/keyword_ideas/live', $payload);
        $items = $this->extractTaskItems($raw);
        $ideas = [];

        foreach ($items as $item) {
            $kw = self::normalizeKeyword((string) ($item['keyword'] ?? ''));
            if ($kw === '') {
                continue;
            }
            $kwInfo = is_array($item['keyword_info'] ?? null) ? $item['keyword_info'] : $item;
            $props = is_array($item['keyword_properties'] ?? null) ? $item['keyword_properties'] : [];
            $intentInfo = is_array($item['search_intent_info'] ?? null) ? $item['search_intent_info'] : [];

            $vol = max(0, (int) ($kwInfo['search_volume'] ?? 0));
            $cpc = round(max(0.0, (float) ($kwInfo['cpc'] ?? 0.0)), 4);
            $comp = isset($kwInfo['competition']) && is_numeric($kwInfo['competition'])
                ? round(max(0.0, min(1.0, (float) $kwInfo['competition'])), 4)
                : null;
            $trends = $this->normalizeMonthlySearches($kwInfo['monthly_searches'] ?? []);
            $kdRaw = isset($props['keyword_difficulty']) && is_numeric($props['keyword_difficulty'])
                ? (int) max(0, min(100, round((float) $props['keyword_difficulty'])))
                : null;

            $intent = strtolower(trim((string) ($intentInfo['main_intent'] ?? '')));
            if (!in_array($intent, ['informational', 'commercial', 'transactional', 'navigational'], true)) {
                $intent = $this->kdCalculator->classifyIntent($kw)['intent'];
            }

            $kd = $kdRaw ?? $this->kdCalculator->calculate($kw, [])['kdScore'];
            $entry = [
                'keyword' => $kw,
                'locationCode' => $locationCode,
                'languageCode' => $langCode,
                'searchVolume' => $vol,
                'cpc' => $cpc,
                'competition' => $comp,
                'kdScore' => $kd,
                'intent' => $intent,
                'monthlyTrends' => $trends,
                'topSerp' => [],
                'sourceProvider' => 'dataforseo_labs',
            ];

            // Store/refresh cache only if not already cached with full SERP snapshot
            if ($this->getCachedKeyword($kw, $locationCode, $langCode) === null) {
                $this->upsertCache($entry);
            }

            $ideas[] = $entry;
        }

        return [
            'seed' => $normSeed,
            'locationCode' => $locationCode,
            'languageCode' => $langCode,
            'ideas' => array_slice($ideas, 0, $safeLimit),
            'apiCalls' => 1,
        ];
    }

    /**
     * Fetches Google Ads search volume, CPC, competition & 12-month history.
     *
     * @param list<string> $keywords
     * @return array<string, array<string, mixed>>
     */
    private function fetchSearchVolumes(array $keywords, int $locationCode, string $languageCode): array
    {
        $payload = [[
            'keywords' => array_values($keywords),
            'location_code' => $locationCode,
            'language_code' => strtolower(trim($languageCode)),
        ]];

        $raw = $this->post('/keywords_data/google_ads/search_volume/live', $payload);
        $items = $this->extractTaskItems($raw);
        $mapped = [];

        foreach ($items as $item) {
            $kw = self::normalizeKeyword((string) ($item['keyword'] ?? ''));
            if ($kw === '') {
                continue;
            }
            $compVal = $item['competition_index'] ?? $item['competition'] ?? null;
            $compNorm = null;
            if (is_numeric($compVal)) {
                $compNorm = (float) $compVal > 1.0 ? round(((float) $compVal) / 100.0, 4) : round((float) $compVal, 4);
            }

            $mapped[$kw] = [
                'searchVolume' => max(0, (int) ($item['search_volume'] ?? 0)),
                'cpc' => round(max(0.0, (float) ($item['cpc'] ?? 0.0)), 4),
                'competition' => $compNorm,
                'monthlyTrends' => $this->normalizeMonthlySearches($item['monthly_searches'] ?? []),
            ];
        }

        return $mapped;
    }

    /**
     * Fetches Top-10 live organic Google SERP results including referringDomains and domainRank.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchLiveOrganicSerp(string $keyword, int $locationCode, string $languageCode): array
    {
        $payload = [[
            'keyword' => $keyword,
            'location_code' => $locationCode,
            'language_code' => strtolower(trim($languageCode)),
            'device' => 'desktop',
            'depth' => 10,
            'load_async_ai_overview' => false,
        ]];

        $raw = $this->post('/serp/google/organic/live/advanced', $payload);
        $items = $this->extractTaskItems($raw);
        $organic = [];

        foreach ($items as $item) {
            if (($item['type'] ?? '') !== 'organic') {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $backlinks = is_array($item['backlinks_info'] ?? null) ? $item['backlinks_info'] : [];
            $refDomains = (int) ($backlinks['referring_domains'] ?? $item['referring_domains'] ?? 0);
            $domainRank = (float) ($backlinks['rank'] ?? $backlinks['main_domain_rank'] ?? $item['domain_rank'] ?? 0.0);

            $organic[] = [
                'rank' => (int) ($item['rank_group'] ?? $item['rank_absolute'] ?? (count($organic) + 1)),
                'url' => $url,
                'domain' => strtolower((string) ($item['domain'] ?? parse_url($url, PHP_URL_HOST) ?? '')),
                'title' => (string) ($item['title'] ?? ''),
                'description' => (string) ($item['description'] ?? ''),
                'referringDomains' => max(0, $refDomains),
                'domainRank' => round(max(0.0, $domainRank), 2),
            ];

            if (count($organic) >= 10) {
                break;
            }
        }

        return $organic;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function upsertCache(array $record): array
    {
        $normKw = self::normalizeKeyword((string) $record['keyword']);
        $locationCode = (int) $record['locationCode'];
        $langCode = strtolower(trim((string) $record['languageCode']));
        $cacheKey = self::buildCacheKey($normKw, $locationCode, $langCode);
        $now = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate('Y-m-d H:i:s', time() + (self::CACHE_TTL_DAYS * 86400));

        $trendsJson = json_encode($record['monthlyTrends'] ?? [], JSON_UNESCAPED_SLASHES);
        $serpJson = json_encode($record['topSerp'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $existsStmt = $this->pdo->prepare('SELECT cache_key FROM keyword_metrics_cache WHERE cache_key = :k LIMIT 1');
        $existsStmt->execute(['k' => $cacheKey]);

        $params = [
            'cache_key' => $cacheKey,
            'keyword_normalized' => substr($normKw, 0, 255),
            'location_code' => $locationCode,
            'language_code' => substr($langCode, 0, 10),
            'search_volume' => (int) ($record['searchVolume'] ?? 0),
            'cpc' => (float) ($record['cpc'] ?? 0.0),
            'competition' => $record['competition'],
            'kd_score' => (int) ($record['kdScore'] ?? 0),
            'intent_label' => (string) ($record['intent'] ?? 'informational'),
            'monthly_trends_json' => $trendsJson ?: '[]',
            'top_serp_snapshot_json' => $serpJson ?: '[]',
            'source_provider' => substr((string) ($record['sourceProvider'] ?? 'dataforseo'), 0, 32),
            'fetched_at' => $now,
            'expires_at' => $expiresAt,
        ];

        if ($existsStmt->fetch() !== false) {
            $upd = $this->pdo->prepare(
                'UPDATE keyword_metrics_cache
                 SET keyword_normalized = :keyword_normalized,
                     location_code = :location_code,
                     language_code = :language_code,
                     search_volume = :search_volume,
                     cpc = :cpc,
                     competition = :competition,
                     kd_score = :kd_score,
                     intent_label = :intent_label,
                     monthly_trends_json = :monthly_trends_json,
                     top_serp_snapshot_json = :top_serp_snapshot_json,
                     source_provider = :source_provider,
                     fetched_at = :fetched_at,
                     expires_at = :expires_at
                 WHERE cache_key = :cache_key'
            );
            $upd->execute($params);
        } else {
            $ins = $this->pdo->prepare(
                'INSERT INTO keyword_metrics_cache (
                    cache_key, keyword_normalized, location_code, language_code,
                    search_volume, cpc, competition, kd_score, intent_label,
                    monthly_trends_json, top_serp_snapshot_json, source_provider,
                    fetched_at, expires_at
                ) VALUES (
                    :cache_key, :keyword_normalized, :location_code, :language_code,
                    :search_volume, :cpc, :competition, :kd_score, :intent_label,
                    :monthly_trends_json, :top_serp_snapshot_json, :source_provider,
                    :fetched_at, :expires_at
                )'
            );
            $ins->execute($params);
        }

        return [
            'cacheKey' => $cacheKey,
            'keyword' => $normKw,
            'locationCode' => $locationCode,
            'languageCode' => $langCode,
            'searchVolume' => $params['search_volume'],
            'cpc' => $params['cpc'],
            'competition' => $params['competition'],
            'kdScore' => $params['kd_score'],
            'intent' => $params['intent_label'],
            'monthlyTrends' => $record['monthlyTrends'] ?? [],
            'topSerp' => $record['topSerp'] ?? [],
            'sourceProvider' => $params['source_provider'],
            'fetchedAt' => $now,
            'expiresAt' => $expiresAt,
        ];
    }

    /**
     * @param array<mixed, mixed> $rawResponse
     * @return list<array<string, mixed>>
     */
    private function extractTaskItems(array $rawResponse): array
    {
        $tasks = is_array($rawResponse['tasks'] ?? null) ? $rawResponse['tasks'] : [];
        if ($tasks === []) {
            return [];
        }
        $first = $tasks[0];
        $statusCode = (int) ($first['status_code'] ?? 20000);
        if ($statusCode >= 40000) {
            throw new HttpException(502, 'dataforseo_task_error', (string) ($first['status_message'] ?? 'DataForSEO task error'));
        }
        $results = is_array($first['result'] ?? null) ? $first['result'] : [];
        if ($results === []) {
            return [];
        }
        // Labs/SERP wrap items inside result[0]['items']; Google Ads volume puts keyword objects directly in result[]
        if (isset($results[0]['items']) && is_array($results[0]['items'])) {
            return $results[0]['items'];
        }
        return $results;
    }

    /**
     * @return list<array{year: int, month: int, searchVolume: int}>
     */
    private function normalizeMonthlySearches(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 12) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $out[] = [
                'year' => (int) ($entry['year'] ?? 0),
                'month' => (int) ($entry['month'] ?? 0),
                'searchVolume' => max(0, (int) ($entry['search_volume'] ?? 0)),
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        $url = rtrim($this->baseUrl, '/') . $path;
        if ($this->transport !== null) {
            return ($this->transport)($path, $payload, $url);
        }

        if (trim($this->login) === '' || trim($this->password) === '') {
            throw new HttpException(
                503,
                'dataforseo_not_configured',
                'DataForSEO login/password credentials are not configured in app_core/config/env.php.'
            );
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for DataForSEO.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_USERPWD => $this->login . ':' . $this->password,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '[]',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        \App\Core\Tls::apply($ch);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw)) {
            $this->logger?->warning('DataForSEO network error', ['path' => $path, 'error' => $err]);
            throw new HttpException(502, 'dataforseo_network_error', 'DataForSEO API connection failed.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || $status >= 400) {
            $msg = is_array($decoded) ? (string) ($decoded['status_message'] ?? "HTTP {$status}") : "HTTP {$status}";
            throw new HttpException(502, 'dataforseo_api_error', "DataForSEO request failed: {$msg}");
        }

        return $decoded;
    }
}

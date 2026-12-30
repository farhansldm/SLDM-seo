<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Crawler\BrowserRenderer;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use PDO;

/**
 * Builds keyword ideas from the website's own crawled or rendered pages.
 * Uses stopword filtering, weighted phrase scoring, and deterministic intent classification.
 * Search volume and difficulty stay empty because this source does not measure them.
 */
final class SiteKeywordIdeas
{
    /** @var array<string, true> */
    private const STOP_WORDS = [
        'the' => true, 'and' => true, 'for' => true, 'with' => true, 'that' => true, 'this' => true,
        'from' => true, 'your' => true, 'you' => true, 'our' => true, 'are' => true, 'was' => true,
        'were' => true, 'will' => true, 'can' => true, 'has' => true, 'have' => true, 'had' => true,
        'not' => true, 'but' => true, 'all' => true, 'any' => true, 'more' => true, 'most' => true,
        'out' => true, 'about' => true, 'into' => true, 'than' => true, 'then' => true, 'them' => true,
        'they' => true, 'their' => true, 'what' => true, 'when' => true, 'where' => true, 'which' => true,
        'who' => true, 'why' => true, 'how' => true, 'here' => true, 'there' => true, 'been' => true,
        'also' => true, 'just' => true, 'very' => true, 'some' => true, 'such' => true, 'each' => true,
        'other' => true, 'only' => true, 'over' => true, 'under' => true, 'after' => true, 'before' => true,
        'through' => true, 'between' => true, 'within' => true, 'without' => true, 'every' => true,
        'being' => true, 'does' => true, 'did' => true, 'done' => true, 'its' => true, 'get' => true,
        'got' => true, 'let' => true, 'may' => true, 'must' => true, 'need' => true, 'new' => true,
        'now' => true, 'off' => true, 'one' => true, 'two' => true, 'own' => true, 'per' => true,
        'put' => true, 'see' => true, 'use' => true, 'used' => true, 'using' => true, 'way' => true,
        'click' => true, 'read' => true, 'learn' => true, 'privacy' => true, 'policy' => true,
        'terms' => true, 'cookie' => true, 'cookies' => true, 'copyright' => true, 'reserved' => true,
        'rights' => true, 'home' => true, 'menu' => true, 'skip' => true, 'content' => true, 'page' => true,
        'website' => true, 'site' => true, 'http' => true, 'https' => true, 'www' => true, 'com' => true,
    ];

    private readonly KdCalculator $kdCalculator;

    public function __construct(
        private readonly PDO $pdo,
        private readonly SafeHttpClient $http,
        private readonly DomAnalyzer $dom,
        private readonly BrowserRenderer $renderer,
        ?KdCalculator $kdCalculator = null,
    ) {
        $this->kdCalculator = $kdCalculator ?? new KdCalculator();
    }

    /**
     * @return array{seed: string, locationCode: int, languageCode: string, ideas: list<array<string, mixed>>, apiCalls: int, source: string}
     */
    public function suggest(string $workspaceId, string $projectId, string $seed, int $locationCode, string $languageCode, int $limit): array
    {
        $project = $this->pdo->prepare(
            'SELECT domain, primary_country, target_locations_json FROM projects WHERE id = :id AND workspace_id = :workspace_id LIMIT 1'
        );
        $project->execute(['id' => $projectId, 'workspace_id' => $workspaceId]);
        $row = $project->fetch();
        if (!is_array($row)) {
            return [
                'seed' => $seed,
                'locationCode' => $locationCode,
                'languageCode' => $languageCode,
                'ideas' => [],
                'apiCalls' => 0,
                'source' => 'site_crawl',
            ];
        }

        $weighted = $this->weightedPhrasesFromCrawl($workspaceId, $projectId);
        if ($weighted === []) {
            $weighted = $this->weightedPhrasesFromLiveSite((string) $row['domain']);
        }

        $seedNorm = strtolower(trim((string) preg_replace('/\s+/u', ' ', $seed)));
        $seedTokens = $this->significantTokens($seedNorm);
        $scored = [];
        if ($seedNorm !== '' && strlen($seedNorm) >= 3) {
            $scored[$seedNorm] = 1000.0;
        }
        foreach ($weighted as $phrase => $weight) {
            if (strlen($phrase) < 3 || strlen($phrase) > 70) {
                continue;
            }
            $matchesSeed = $seedNorm === ''
                || str_contains($phrase, $seedNorm)
                || ($seedTokens !== [] && $this->sharesToken($phrase, $seedTokens));
            if (!$matchesSeed) {
                continue;
            }
            $wordCount = substr_count($phrase, ' ') + 1;
            $bonus = 1.0;
            if ($seedNorm !== '' && str_contains($phrase, $seedNorm)) {
                $bonus += 6.0;
            }
            if ($wordCount >= 2 && $wordCount <= 3) {
                $bonus += 2.0;
            } elseif ($wordCount === 4) {
                $bonus += 0.5;
            }
            $scored[$phrase] = max($scored[$phrase] ?? 0.0, 0.0) + ($weight * $bonus);
        }
        arsort($scored);

        $ideas = [];
        foreach (array_keys($scored) as $keyword) {
            $intent = $this->kdCalculator->classifyIntent($keyword, [])['intent'];
            $ideas[] = [
                'keyword' => $keyword,
                'locationCode' => $locationCode,
                'languageCode' => $languageCode,
                'searchVolume' => null,
                'cpc' => null,
                'competition' => null,
                'kdScore' => null,
                'intent' => $intent,
                'monthlyTrends' => [],
                'topSerp' => [],
                'sourceProvider' => 'site_crawl',
            ];
            if (count($ideas) >= $limit) {
                break;
            }
        }

        return [
            'seed' => $seed,
            'locationCode' => $locationCode,
            'languageCode' => $languageCode,
            'ideas' => $ideas,
            'apiCalls' => 0,
            'source' => 'site_crawl',
        ];
    }

    /**
     * @return array<string, float>
     */
    private function weightedPhrasesFromCrawl(string $workspaceId, string $projectId): array
    {
        $run = $this->pdo->prepare(
            "SELECT id FROM audit_runs
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND status = 'completed'
             ORDER BY created_at DESC LIMIT 1"
        );
        $run->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        $audit = $run->fetch();
        if (!is_array($audit)) {
            return [];
        }
        $pages = $this->pdo->prepare(
            'SELECT url, title, h1, meta_description, word_count FROM crawled_pages
             WHERE workspace_id = :workspace_id AND audit_run_id = :audit_run_id'
        );
        $pages->execute(['workspace_id' => $workspaceId, 'audit_run_id' => $audit['id']]);
        $weights = [];
        foreach ($pages->fetchAll() as $page) {
            if ((int) ($page['word_count'] ?? 0) < 40) {
                continue;
            }
            $this->accumulateText($weights, (string) ($page['h1'] ?? ''), 5.0);
            $this->accumulateText($weights, (string) ($page['title'] ?? ''), 4.0);
            $this->accumulateText($weights, (string) ($page['meta_description'] ?? ''), 2.0);
            $path = (string) (parse_url((string) ($page['url'] ?? ''), PHP_URL_PATH) ?? '');
            $slug = trim(str_replace(['/', '-', '_', '.html', '.php'], ' ', $path));
            if ($slug !== '') {
                $this->accumulateText($weights, $slug, 3.0);
            }
        }
        return $weights;
    }

    /**
     * @return array<string, float>
     */
    private function weightedPhrasesFromLiveSite(string $domain): array
    {
        $url = 'https://' . preg_replace('#^https?://#i', '', $domain) . '/';
        try {
            $valid = $this->http->validateUrl($url);
            $fetched = $this->http->fetch($valid['normalizedUrl']);
        } catch (\Throwable) {
            return [];
        }
        if ((int) ($fetched['statusCode'] ?? 0) < 200 || (int) ($fetched['statusCode'] ?? 0) >= 400 || (string) ($fetched['body'] ?? '') === '') {
            return [];
        }
        $html = (string) ($fetched['body'] ?? '');
        $analyzed = $this->dom->analyze($url, (string) ($fetched['finalUrl'] ?? $url), (int) ($fetched['statusCode'] ?? 200), $html, [], 0, 0, 0);
        if (!empty($analyzed['isClientRendered'])) {
            $rendered = $this->renderer->render((string) ($fetched['finalUrl'] ?? $url));
            if (is_string($rendered)) {
                $analyzed = $this->dom->analyze($url, (string) ($fetched['finalUrl'] ?? $url), (int) ($fetched['statusCode'] ?? 200), $rendered, [], 0, 0, 0);
                $html = $rendered;
            }
        }
        $weights = [];
        $this->accumulateText($weights, (string) ($analyzed['h1'] ?? ''), 5.0);
        $this->accumulateText($weights, (string) ($analyzed['title'] ?? ''), 4.0);
        $this->accumulateText($weights, (string) ($analyzed['metaDescription'] ?? ''), 2.0);
        $this->accumulateText($weights, $this->dom->extractCleanBodyText($html), 0.75);
        return $weights;
    }

    /**
     * @param array<string, float> $weights
     */
    private function accumulateText(array &$weights, string $text, float $weight): void
    {
        if (trim($text) === '') {
            return;
        }
        // Split around brand/title separators so phrases don't bleed across "|", "–", or ":"
        $segments = preg_split('/[|\x{2013}\x{2014}:\;\.\!\?]+/u', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [];
        foreach ($segments as $segment) {
            $clean = strtolower(trim((string) preg_replace('/[^a-z0-9\s]+/i', ' ', $segment)));
            $tokens = $this->significantTokens($clean);
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                for ($len = 2; $len <= 4 && $i + $len <= $count; $len++) {
                    $phrase = implode(' ', array_slice($tokens, $i, $len));
                    if (strlen($phrase) >= 5 && strlen($phrase) <= 70) {
                        $weights[$phrase] = ($weights[$phrase] ?? 0.0) + $weight;
                    }
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function significantTokens(string $text): array
    {
        $words = preg_split('/\s+/', strtolower(trim($text))) ?: [];
        $out = [];
        foreach ($words as $word) {
            if (strlen($word) < 3 || isset(self::STOP_WORDS[$word]) || ctype_digit($word)) {
                continue;
            }
            $out[] = $word;
        }
        return $out;
    }

    /**
     * @param list<string> $seedTokens
     */
    private function sharesToken(string $keyword, array $seedTokens): bool
    {
        foreach ($seedTokens as $token) {
            if (strlen($token) > 2 && str_contains($keyword, $token)) {
                return true;
            }
        }
        return false;
    }
}

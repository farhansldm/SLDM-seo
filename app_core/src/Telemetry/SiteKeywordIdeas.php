<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Crawler\BrowserRenderer;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use PDO;

/**
 * Builds keyword ideas from the website's own crawled or rendered pages.
 * Search volume and difficulty stay empty because this source does not measure them.
 */
final class SiteKeywordIdeas
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SafeHttpClient $http,
        private readonly DomAnalyzer $dom,
        private readonly BrowserRenderer $renderer,
    ) {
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

        $phrases = $this->phrasesFromCrawl($workspaceId, $projectId);
        if ($phrases === []) {
            $phrases = $this->phrasesFromLiveSite((string) $row['domain']);
        }

        $seedNorm = strtolower(trim($seed));
        $ideas = [];
        $seen = [];
        $candidates = array_merge([$seedNorm], $phrases);
        foreach ($candidates as $phrase) {
            $keyword = strtolower(trim(html_entity_decode($phrase, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $keyword = (string) preg_replace('/\s+/u', ' ', $keyword);
            if ($keyword === '' || isset($seen[$keyword]) || strlen($keyword) < 3 || strlen($keyword) > 80) {
                continue;
            }
            if ($seedNorm !== '' && !str_contains($keyword, $seedNorm) && !str_contains($seedNorm, $keyword) && !$this->sharesToken($keyword, $seedNorm)) {
                continue;
            }
            $seen[$keyword] = true;
            $ideas[] = [
                'keyword' => $keyword,
                'locationCode' => $locationCode,
                'languageCode' => $languageCode,
                'searchVolume' => null,
                'cpc' => null,
                'competition' => null,
                'kdScore' => null,
                'intent' => 'commercial',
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
     * @return list<string>
     */
    private function phrasesFromCrawl(string $workspaceId, string $projectId): array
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
            'SELECT title, h1, meta_description, word_count FROM crawled_pages
             WHERE workspace_id = :workspace_id AND audit_run_id = :audit_run_id'
        );
        $pages->execute(['workspace_id' => $workspaceId, 'audit_run_id' => $audit['id']]);
        $phrases = [];
        foreach ($pages->fetchAll() as $page) {
            if ((int) ($page['word_count'] ?? 0) < 40) {
                return [];
            }
            foreach (['title', 'h1', 'meta_description'] as $field) {
                if (!empty($page[$field])) {
                    $phrases[] = (string) $page[$field];
                    foreach ($this->chunks((string) $page[$field]) as $chunk) {
                        $phrases[] = $chunk;
                    }
                }
            }
        }
        return $phrases;
    }

    /**
     * @return list<string>
     */
    private function phrasesFromLiveSite(string $domain): array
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
        $phrases = [];
        foreach (['title', 'h1', 'metaDescription'] as $field) {
            if (!empty($analyzed[$field])) {
                $phrases[] = (string) $analyzed[$field];
                foreach ($this->chunks((string) $analyzed[$field]) as $chunk) {
                    $phrases[] = $chunk;
                }
            }
        }
        $text = $this->dom->extractCleanBodyText($html);
        foreach ($this->chunks($text) as $chunk) {
            $phrases[] = $chunk;
        }
        return $phrases;
    }

    /**
     * @return list<string>
     */
    private function chunks(string $text): array
    {
        $clean = strtolower(trim((string) preg_replace('/[^a-z0-9\s]+/i', ' ', $text)));
        $words = preg_split('/\s+/', $clean) ?: [];
        $words = array_values(array_filter($words, static fn (string $word): bool => strlen($word) > 2));
        $out = [];
        $count = count($words);
        for ($i = 0; $i < $count; $i++) {
            for ($len = 2; $len <= 4 && $i + $len <= $count; $len++) {
                $out[] = implode(' ', array_slice($words, $i, $len));
            }
        }
        return $out;
    }

    private function sharesToken(string $keyword, string $seed): bool
    {
        $seedTokens = preg_split('/\s+/', $seed) ?: [];
        foreach ($seedTokens as $token) {
            if (strlen($token) > 2 && str_contains($keyword, $token)) {
                return true;
            }
        }
        return false;
    }
}

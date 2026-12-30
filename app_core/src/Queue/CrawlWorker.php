<?php

declare(strict_types=1);

namespace App\Queue;

use App\Core\Logger;
use App\Core\Uuid;
use App\Crawler\BrowserRenderer;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use DOMDocument;
use DOMXPath;
use PDO;
use RuntimeException;
use Throwable;

final class CrawlWorker
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly JobQueue $queue,
        private readonly SafeHttpClient $http,
        private readonly DomAnalyzer $dom,
        private readonly ?Logger $logger = null,
        private readonly ?BrowserRenderer $renderer = null,
    ) {
    }

    /**
     * Executes a claimed crawl_audit job within bounded memory.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function handleJob(array $job): array
    {
        $jobId = (string) ($job['id'] ?? '');
        $workspaceId = (string) ($job['workspaceId'] ?? '');
        $projectId = (string) ($job['projectId'] ?? '');
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $auditRunId = (string) ($payload['auditRunId'] ?? '');
        $maxPages = max(1, min(
            defined('SLDM_CRAWL_DEFAULT_MAX_PAGES') ? SLDM_CRAWL_DEFAULT_MAX_PAGES : 100,
            (int) ($payload['maxPages'] ?? 25)
        ));

        if ($workspaceId === '' || $projectId === '' || $auditRunId === '') {
            throw new RuntimeException('Crawl job is missing workspaceId, projectId, or auditRunId.');
        }

        $projStmt = $this->pdo->prepare(
            'SELECT id, workspace_id, domain, name FROM projects WHERE id = :id AND workspace_id = :wid LIMIT 1'
        );
        $projStmt->execute(['id' => $projectId, 'wid' => $workspaceId]);
        $project = $projStmt->fetch();
        if (!is_array($project)) {
            throw new RuntimeException('Target project not found in workspace.');
        }

        $domain = (string) $project['domain'];
        $startedAt = gmdate('Y-m-d H:i:s');
        $startMicro = microtime(true);

        $this->updateAuditRunStatus($auditRunId, $workspaceId, 'running', ['started_at' => $startedAt]);
        $this->queue->updateProgress($jobId, 5, "Inspecting robots.txt and sitemaps for {$domain}");

        try {
            $origin = 'https://' . preg_replace('#^https?://#i', '', $domain);
            $origin = rtrim($origin, '/');
            $homeUrl = $origin . '/';

            $robots = $this->http->fetchRobotsTxt($origin);
            $crawlDelay = (float) ($robots['crawlDelay'] ?? 0.0);

            $sitemapResult = $this->discoverSitemapUrls($origin, $robots['sitemaps'] ?? [], $maxPages);
            $seedQueue = [];
            $seenUrls = [];

            $enqueueUrl = function (string $candidateUrl, int $depth) use (&$seedQueue, &$seenUrls, $robots, $maxPages): void {
                if (count($seenUrls) >= $maxPages * 2) {
                    return;
                }
                try {
                    $valid = $this->http->validateUrl($candidateUrl);
                    $norm = $valid['normalizedUrl'];
                } catch (Throwable) {
                    return;
                }
                $path = (string) (parse_url($norm, PHP_URL_PATH) ?? '/');
                if (preg_match('/\.(?:md|txt|json|xml|pdf|zip|csv|tsv|svg|png|jpe?g|webp|gif|ico|css|js|mjs|woff2?|ttf|eot|mp4|mp3|wav)$/i', $path) === 1) {
                    return;
                }
                $query = (string) (parse_url($norm, PHP_URL_QUERY) ?? '');
                $pathWithQuery = $query !== '' ? "{$path}?{$query}" : $path;

                if (!SafeHttpClient::isPathAllowed($pathWithQuery, $robots['rules'])) {
                    return;
                }
                if (isset($seenUrls[$norm])) {
                    return;
                }
                $seenUrls[$norm] = true;
                $seedQueue[] = ['url' => $norm, 'depth' => $depth];
            };

            if (!$robots['disallowAll']) {
                $sitemapUrls = $sitemapResult['urls'];
                sort($sitemapUrls, SORT_STRING);
                $enqueueUrl($homeUrl, 0);
                foreach ($sitemapUrls as $smUrl) {
                    if (count($seedQueue) >= $maxPages) {
                        break;
                    }
                    $enqueueUrl($smUrl, 1);
                }
            }

            $analyzedPages = [];
            $siteIssues = [];

            if ($robots['disallowAll']) {
                $siteIssues[] = [
                    'id' => substr(hash('sha256', 'robots_block|' . $domain), 0, 16),
                    'checkType' => 'robots_block',
                    'severity' => 'critical',
                    'status' => 'open',
                    'description' => 'robots.txt contains Disallow: /, blocking search engines from crawling the site.',
                    'recommendation' => 'Remove Disallow: / in robots.txt so indexable pages can be crawled.',
                ];
            }

            if ($sitemapResult['urls'] === []) {
                $siteIssues[] = [
                    'id' => substr(hash('sha256', 'sitemap_gap|' . $domain), 0, 16),
                    'checkType' => 'sitemap_gap',
                    'severity' => 'low',
                    'status' => 'open',
                    'description' => 'No accessible XML sitemap URLs discovered at /sitemap.xml or via robots.txt.',
                    'recommendation' => 'Publish a valid XML sitemap and reference it cleanly inside robots.txt.',
                ];
            }

            $cursor = 0;
            $batchSize = SafeHttpClient::DEFAULT_HOST_CONCURRENCY; // strictly <= 2 concurrent handles per host
            while ($cursor < count($seedQueue) && count($analyzedPages) < $maxPages) {
                $remainingBudget = $maxPages - count($analyzedPages);
                $chunkMeta = array_slice($seedQueue, $cursor, min($batchSize, $remainingBudget));
                $cursor += count($chunkMeta);

                $batchUrls = array_map(static fn (array $item): string => (string) $item['url'], $chunkMeta);
                $responses = $this->http->fetchBatch($batchUrls, $batchSize, $crawlDelay);

                foreach ($chunkMeta as $idx => $meta) {
                    $resp = $responses[$idx] ?? ['ok' => false, 'url' => $meta['url'], 'error' => 'Missing transport response'];
                    $depth = (int) $meta['depth'];

                    if (($resp['ok'] ?? false) !== true) {
                        $analyzed = $this->dom->analyze(
                            (string) $meta['url'],
                            (string) $meta['url'],
                            0,
                            '',
                            [],
                            0,
                            0,
                            $depth
                        );
                        $analyzed['issues'][0]['description'] = 'Fetch failed: ' . (string) ($resp['error'] ?? 'Unknown network error');
                    } else {
                        $respHeaders = is_array($resp['headers'] ?? null) ? $resp['headers'] : [];
                        $contentType = strtolower(trim((string) ($respHeaders['content-type'] ?? '')));
                        if ($contentType !== '' && !str_contains($contentType, 'text/html') && !str_contains($contentType, 'application/xhtml+xml')) {
                            // Skip non-HTML assets (Markdown, JSON, PDF, images, etc.) so they are not scored as broken HTML pages.
                            continue;
                        }
                        $htmlBody = (string) ($resp['body'] ?? '');
                        $analyzed = $this->dom->analyze(
                            (string) $meta['url'],
                            (string) ($resp['finalUrl'] ?? $meta['url']),
                            (int) ($resp['statusCode'] ?? 200),
                            $htmlBody,
                            is_array($resp['headers'] ?? null) ? $resp['headers'] : [],
                            (int) ($resp['loadTimeMs'] ?? 0),
                            (int) ($resp['redirectHops'] ?? 0),
                            $depth
                        );
                        unset($htmlBody); // Release raw HTML immediately to protect CloudLinux RAM ceiling
                        if (!empty($analyzed['isClientRendered']) && $this->renderer !== null) {
                            $rendered = $this->renderer->render((string) ($resp['finalUrl'] ?? $meta['url']));
                            if (is_string($rendered)) {
                                $analyzed = $this->dom->analyze(
                                    (string) $meta['url'],
                                    (string) ($resp['finalUrl'] ?? $meta['url']),
                                    (int) ($resp['statusCode'] ?? 200),
                                    $rendered,
                                    is_array($resp['headers'] ?? null) ? $resp['headers'] : [],
                                    (int) ($resp['loadTimeMs'] ?? 0),
                                    (int) ($resp['redirectHops'] ?? 0),
                                    $depth
                                );
                            }
                        }
                    }

                    // Discover internal links if budget remains
                    if (count($seedQueue) < $maxPages && $depth < 3 && !empty($analyzed['discoveredLinks'])) {
                        foreach ($analyzed['discoveredLinks'] as $discoveredUrl) {
                            if (count($seedQueue) >= $maxPages) {
                                break;
                            }
                            $enqueueUrl((string) $discoveredUrl, $depth + 1);
                        }
                    }
                    unset($analyzed['discoveredLinks']);

                    $analyzedPages[] = $analyzed;
                }

                $crawledCount = count($analyzedPages);
                $estTotal = max($crawledCount, min($maxPages, count($seedQueue)));
                $pct = 10 + (int) round(($crawledCount / max(1, $estTotal)) * 75);
                $this->queue->updateProgress(
                    $jobId,
                    min(85, $pct),
                    "Crawled {$crawledCount} / {$estTotal} page(s) on {$domain}"
                );
                $this->pdo->prepare('UPDATE audit_runs SET pages_crawled = :cnt, total_pages = :tot WHERE id = :id')
                    ->execute(['cnt' => $crawledCount, 'tot' => $estTotal, 'id' => $auditRunId]);
            }

            // Cross-page canonical loop/chain + duplicate content_hash pass
            $crossStats = $this->dom->applyCrossPageDiagnostics($analyzedPages);

            // Attach any site-level issues onto the first crawled page (or create summary record)
            if ($analyzedPages !== [] && $siteIssues !== []) {
                $analyzedPages[0]['issues'] = array_merge($siteIssues, $analyzedPages[0]['issues']);
            }

            $allIssues = [];
            $schemaSet = [];
            $severityCounts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];
            $now = gmdate('Y-m-d H:i:s');

            $this->pdo->prepare('DELETE FROM crawled_pages WHERE audit_run_id = :run_id AND workspace_id = :wid')
                ->execute(['run_id' => $auditRunId, 'wid' => $workspaceId]);

            $insPage = $this->pdo->prepare(
                'INSERT INTO crawled_pages (
                    id, workspace_id, project_id, audit_run_id, url, url_hash, final_url, redirect_hops,
                    status_code, title, title_pixel_width, meta_description, meta_pixel_width, h1,
                    headings_outline_json, canonical_url, canonical_status, hreflang_json, robots_meta,
                    is_indexable, is_client_rendered, word_count, text_html_ratio, load_time_ms, depth,
                    internal_links_count, external_links_count, images_total, images_missing_alt,
                    schema_types_json, json_ld_errors_json, open_graph_complete, content_hash,
                    issues_json, resolved_issues_json, crawled_at
                ) VALUES (
                    :id, :workspace_id, :project_id, :audit_run_id, :url, :url_hash, :final_url, :redirect_hops,
                    :status_code, :title, :title_pixel_width, :meta_description, :meta_pixel_width, :h1,
                    :headings_outline_json, :canonical_url, :canonical_status, :hreflang_json, :robots_meta,
                    :is_indexable, :is_client_rendered, :word_count, :text_html_ratio, :load_time_ms, :depth,
                    :internal_links_count, :external_links_count, :images_total, :images_missing_alt,
                    :schema_types_json, :json_ld_errors_json, :open_graph_complete, :content_hash,
                    :issues_json, :resolved_issues_json, :crawled_at
                )'
            );

            foreach ($analyzedPages as $page) {
                $pageIssues = is_array($page['issues'] ?? null) ? $page['issues'] : [];
                foreach ($pageIssues as $iss) {
                    $allIssues[] = $iss;
                    $sev = (string) ($iss['severity'] ?? 'low');
                    if (isset($severityCounts[$sev]) && ($iss['status'] ?? 'open') === 'open') {
                        $severityCounts[$sev]++;
                    }
                }
                foreach ($page['schemaTypes'] ?? [] as $st) {
                    $schemaSet[(string) $st] = true;
                }

                $insPage->execute([
                    'id' => Uuid::v4(),
                    'workspace_id' => $workspaceId,
                    'project_id' => $projectId,
                    'audit_run_id' => $auditRunId,
                    'url' => substr((string) $page['url'], 0, 2048),
                    'url_hash' => (string) $page['urlHash'],
                    'final_url' => $page['finalUrl'] !== null ? substr((string) $page['finalUrl'], 0, 2048) : null,
                    'redirect_hops' => (int) ($page['redirectHops'] ?? 0),
                    'status_code' => (int) ($page['statusCode'] ?? 0),
                    'title' => $page['title'] !== null ? substr((string) $page['title'], 0, 512) : null,
                    'title_pixel_width' => (int) ($page['titlePixelWidth'] ?? 0),
                    'meta_description' => $page['metaDescription'] !== null ? substr((string) $page['metaDescription'], 0, 1024) : null,
                    'meta_pixel_width' => (int) ($page['metaPixelWidth'] ?? 0),
                    'h1' => $page['h1'] !== null ? substr((string) $page['h1'], 0, 512) : null,
                    'headings_outline_json' => json_encode($page['headingsOutline'] ?? [], JSON_UNESCAPED_SLASHES),
                    'canonical_url' => $page['canonicalUrl'] !== null ? substr((string) $page['canonicalUrl'], 0, 2048) : null,
                    'canonical_status' => (string) ($page['canonicalStatus'] ?? 'missing'),
                    'hreflang_json' => json_encode($page['hreflang'] ?? [], JSON_UNESCAPED_SLASHES),
                    'robots_meta' => $page['robotsMeta'] !== null ? substr((string) $page['robotsMeta'], 0, 255) : null,
                    'is_indexable' => !empty($page['isIndexable']) ? 1 : 0,
                    'is_client_rendered' => !empty($page['isClientRendered']) ? 1 : 0,
                    'word_count' => (int) ($page['wordCount'] ?? 0),
                    'text_html_ratio' => (float) ($page['textHtmlRatio'] ?? 0.0),
                    'load_time_ms' => (int) ($page['loadTimeMs'] ?? 0),
                    'depth' => (int) ($page['depth'] ?? 0),
                    'internal_links_count' => (int) ($page['internalLinksCount'] ?? 0),
                    'external_links_count' => (int) ($page['externalLinksCount'] ?? 0),
                    'images_total' => (int) ($page['imagesTotal'] ?? 0),
                    'images_missing_alt' => (int) ($page['imagesMissingAlt'] ?? 0),
                    'schema_types_json' => json_encode($page['schemaTypes'] ?? [], JSON_UNESCAPED_SLASHES),
                    'json_ld_errors_json' => json_encode($page['jsonLdErrors'] ?? [], JSON_UNESCAPED_SLASHES),
                    'open_graph_complete' => !empty($page['openGraphComplete']) ? 1 : 0,
                    'content_hash' => (string) ($page['contentHash'] ?? hash('sha256', '')),
                    'issues_json' => json_encode($pageIssues, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'resolved_issues_json' => json_encode([], JSON_UNESCAPED_SLASHES),
                    'crawled_at' => $now,
                ]);
            }

            if ($analyzedPages === [] && $siteIssues !== []) {
                $allIssues = $siteIssues;
                foreach ($siteIssues as $iss) {
                    $sev = (string) ($iss['severity'] ?? 'critical');
                    if (isset($severityCounts[$sev])) {
                        $severityCounts[$sev]++;
                    }
                }
            }

            $healthScore = $this->dom->scoreFromIssues($allIssues, count($analyzedPages));
            $elapsedMs = (int) round((microtime(true) - $startMicro) * 1000);
            $diagnostics = [
                'robotsTxtFound' => (bool) ($robots['found'] ?? false),
                'robotsDisallowAll' => (bool) ($robots['disallowAll'] ?? false),
                'robotsCrawlDelay' => (float) ($robots['crawlDelay'] ?? 0.0),
                'sitemapUrlCount' => count($sitemapResult['urls']),
                'schemaTypesFound' => array_keys($schemaSet),
                'duplicateClusters' => (int) $crossStats['duplicateClusters'],
                'canonicalLoops' => (int) $crossStats['canonicalLoops'],
                'elapsedMs' => $elapsedMs,
            ];

            $doneAt = gmdate('Y-m-d H:i:s');
            $this->updateAuditRunStatus($auditRunId, $workspaceId, 'completed', [
                'health_score' => $healthScore,
                'total_pages' => count($analyzedPages),
                'pages_crawled' => count($analyzedPages),
                'issues_critical' => $severityCounts['critical'],
                'issues_high' => $severityCounts['high'],
                'issues_medium' => $severityCounts['medium'],
                'issues_low' => $severityCounts['low'],
                'diagnostics_json' => json_encode($diagnostics, JSON_UNESCAPED_SLASHES),
                'error_message' => null,
                'completed_at' => $doneAt,
            ]);

            $this->pdo->prepare(
                'UPDATE projects SET seo_score = :score, last_audit_at = :at WHERE id = :id AND workspace_id = :wid'
            )->execute([
                'score' => $healthScore,
                'at' => $doneAt,
                'id' => $projectId,
                'wid' => $workspaceId,
            ]);

            $summaryMsg = sprintf(
                'Audit completed: %d page(s), score %d/100',
                count($analyzedPages),
                $healthScore
            );
            $this->queue->markCompleted($jobId, $summaryMsg);

            return [
                'auditRunId' => $auditRunId,
                'healthScore' => $healthScore,
                'pagesCrawled' => count($analyzedPages),
            ];
        } catch (Throwable $e) {
            $this->updateAuditRunStatus($auditRunId, $workspaceId, 'failed', [
                'error_message' => substr($e->getMessage(), 0, 2000),
                'completed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->logger?->error('Crawl worker failed', [
                'auditRunId' => $auditRunId,
                'projectId' => $projectId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * @param list<string> $robotsSitemaps
     * @return array{urls: list<string>}
     */
    private function discoverSitemapUrls(string $origin, array $robotsSitemaps, int $maxUrls): array
    {
        $candidates = $robotsSitemaps !== [] ? $robotsSitemaps : [$origin . '/sitemap.xml'];
        $collected = [];
        $visitedMaps = [];

        foreach ($candidates as $smUrl) {
            if (count($collected) >= $maxUrls) {
                break;
            }
            $this->parseSitemapUrl((string) $smUrl, $origin, $collected, $visitedMaps, $maxUrls, 0);
        }

        $urls = array_values($collected);
        sort($urls, SORT_STRING);

        return ['urls' => array_slice($urls, 0, $maxUrls)];
    }

    /**
     * @param array<string, string> $collected
     * @param array<string, bool> $visitedMaps
     */
    private function parseSitemapUrl(
        string $sitemapUrl,
        string $origin,
        array &$collected,
        array &$visitedMaps,
        int $maxUrls,
        int $depth
    ): void {
        if ($depth > 4 || isset($visitedMaps[$sitemapUrl]) || count($collected) >= $maxUrls) {
            return;
        }
        $visitedMaps[$sitemapUrl] = true;

        try {
            $res = $this->http->fetch($sitemapUrl);
            if ($res['statusCode'] < 200 || $res['statusCode'] >= 300 || trim($res['body']) === '') {
                return;
            }

            $dom = new DOMDocument('1.0', 'UTF-8');
            $prev = libxml_use_internal_errors(true);
            $loaded = @$dom->loadXML($res['body'], LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            if (!$loaded) {
                return;
            }

            $xpath = new DOMXPath($dom);
            $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
            $originBare = preg_replace('/^www\./', '', $originHost) ?? $originHost;

            // Handle <sitemapindex>
            $subMaps = $xpath->query('//*[local-name()="sitemap"]/*[local-name()="loc"]');
            if ($subMaps !== false && $subMaps->length > 0) {
                $subCount = 0;
                foreach ($subMaps as $locNode) {
                    if ($subCount >= 5 || count($collected) >= $maxUrls) {
                        break;
                    }
                    $subUrl = $this->absoluteSitemapLoc(trim($locNode->textContent ?? ''), $origin);
                    if ($subUrl !== '') {
                        $subCount++;
                        $this->parseSitemapUrl($subUrl, $origin, $collected, $visitedMaps, $maxUrls, $depth + 1);
                    }
                }
                return;
            }

            // Handle <urlset>
            $locs = $xpath->query('//*[local-name()="url"]/*[local-name()="loc"]');
            if ($locs !== false) {
                foreach ($locs as $locNode) {
                    if (count($collected) >= $maxUrls) {
                        break;
                    }
                    $locUrl = $this->absoluteSitemapLoc(trim($locNode->textContent ?? ''), $origin);
                    $locHost = strtolower((string) parse_url($locUrl, PHP_URL_HOST));
                    $locBare = preg_replace('/^www\./', '', $locHost) ?? $locHost;
                    if ($locUrl !== '' && $locBare === $originBare) {
                        $collected[$locUrl] = $locUrl;
                    }
                }
            }
        } catch (Throwable) {
            // Skip invalid/unreachable sitemap safely without aborting the main crawl
        }
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function absoluteSitemapLoc(string $loc, string $origin): string
    {
        if ($loc === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $loc) === 1) {
            return $loc;
        }

        return rtrim($origin, '/') . '/' . ltrim($loc, '/');
    }

    private function updateAuditRunStatus(string $auditRunId, string $workspaceId, string $status, array $columns = []): void
    {
        $sets = ['status = :status'];
        $params = ['status' => $status, 'id' => $auditRunId, 'wid' => $workspaceId];
        foreach ($columns as $col => $val) {
            $sets[] = "{$col} = :{$col}";
            $params[$col] = $val;
        }
        $sql = 'UPDATE audit_runs SET ' . implode(', ', $sets) . ' WHERE id = :id AND workspace_id = :wid';
        $this->pdo->prepare($sql)->execute($params);
    }
}

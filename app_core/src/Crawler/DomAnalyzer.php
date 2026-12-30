<?php

declare(strict_types=1);

namespace App\Crawler;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use JsonException;

final class DomAnalyzer
{
    /** @var array<string, float> Severity deductions preserving docs/migration-inventory.md formula */
    public const SEVERITY_WEIGHTS = [
        'critical' => 16.0,
        'high' => 9.0,
        'medium' => 4.0,
        'low' => 1.5,
        'info' => 0.0,
    ];

    public const TITLE_FONT_PX = 20;
    public const META_FONT_PX = 14;
    public const TITLE_MIN_PX = 280;
    public const TITLE_MAX_PX = 580;
    public const META_MIN_PX = 430;
    public const META_MAX_PX = 920;
    public const THIN_CONTENT_MIN_WORDS = 250;

    /** @var array<string, float> Character advance widths at 16px Arial */
    private const ARIAL_16PX_WIDTHS = [
        ' ' => 4.45, '!' => 4.45, '"' => 5.68, '#' => 8.90, '$' => 8.90, '%' => 14.22,
        '&' => 10.67, '\'' => 3.05, '(' => 5.33, ')' => 5.33, '*' => 6.22, '+' => 9.34,
        ',' => 4.45, '-' => 5.33, '.' => 4.45, '/' => 4.45, '0' => 8.90, '1' => 8.90,
        '2' => 8.90, '3' => 8.90, '4' => 8.90, '5' => 8.90, '6' => 8.90, '7' => 8.90,
        '8' => 8.90, '9' => 8.90, ':' => 4.45, ';' => 4.45, '<' => 9.34, '=' => 9.34,
        '>' => 9.34, '?' => 8.90, '@' => 16.24,
        'A' => 10.67, 'B' => 10.67, 'C' => 11.55, 'D' => 11.55, 'E' => 10.67, 'F' => 9.77,
        'G' => 12.44, 'H' => 11.55, 'I' => 4.45, 'J' => 8.00, 'K' => 10.67, 'L' => 8.90,
        'M' => 13.33, 'N' => 11.55, 'O' => 12.44, 'P' => 10.67, 'Q' => 12.44, 'R' => 11.55,
        'S' => 10.67, 'T' => 9.77, 'U' => 11.55, 'V' => 10.67, 'W' => 15.10, 'X' => 10.67,
        'Y' => 10.67, 'Z' => 9.77,
        '[' => 4.45, '\\' => 4.45, ']' => 4.45, '^' => 7.51, '_' => 8.90, '`' => 5.33,
        'a' => 8.90, 'b' => 8.90, 'c' => 8.00, 'd' => 8.90, 'e' => 8.90, 'f' => 4.45,
        'g' => 8.90, 'h' => 8.90, 'i' => 3.55, 'j' => 3.55, 'k' => 8.00, 'l' => 3.55,
        'm' => 13.33, 'n' => 8.90, 'o' => 8.90, 'p' => 8.90, 'q' => 8.90, 'r' => 5.33,
        's' => 8.00, 't' => 4.45, 'u' => 8.90, 'v' => 8.00, 'w' => 11.55, 'x' => 8.00,
        'y' => 8.00, 'z' => 8.00,
        '{' => 5.34, '|' => 4.16, '}' => 5.34, '~' => 9.34,
        '–' => 8.90, '—' => 16.00, '·' => 4.45, '•' => 5.60,
    ];

    /**
     * Measures proportional Arial rendered pixel width for SERP truncation checks.
     */
    public function measureArialPixelWidth(string $text, int $fontSizePx): int
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($clean === '') {
            return 0;
        }

        $scale = $fontSizePx / 16.0;
        $chars = preg_split('//u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return 0;
        }

        $width16 = 0.0;
        foreach ($chars as $ch) {
            if (isset(self::ARIAL_16PX_WIDTHS[$ch])) {
                $width16 += self::ARIAL_16PX_WIDTHS[$ch];
            } elseif (preg_match('/[A-Z]/u', $ch) === 1) {
                $width16 += 10.67;
            } else {
                $width16 += 8.90;
            }
        }

        return (int) round($width16 * $scale);
    }

    /**
     * Parses HTML safely (LIBXML_NONET) and computes all technical SEO metrics and deterministic issues.
     *
     * @param array<string, string> $responseHeaders
     * @return array<string, mixed>
     */
    public function analyze(
        string $pageUrl,
        string $finalUrl,
        int $statusCode,
        string $html,
        array $responseHeaders = [],
        int $loadTimeMs = 0,
        int $redirectHops = 0,
        int $depth = 0
    ): array {
        $normalizedFinal = $this->normalizeComparableUrl($finalUrl !== '' ? $finalUrl : $pageUrl);
        $urlHash = hash('sha256', $this->normalizeComparableUrl($pageUrl));
        $xRobots = strtolower(trim($responseHeaders['x-robots-tag'] ?? ''));

        $issues = [];
        if ($redirectHops > 0) {
            $issues[] = $this->issue(
                $redirectHops > 1 ? 'redirect_chain' : 'redirect',
                $redirectHops > 1 ? 'high' : 'low',
                "URL resolved via {$redirectHops} HTTP redirect hop(s) to {$finalUrl}.",
                'Update internal links to point directly to the final destination URL.'
            );
        }

        if ($loadTimeMs > 5000) {
            $issues[] = $this->issue(
                'slow_page',
                'medium',
                "Slow server response time ({$loadTimeMs} ms > 5000 ms).",
                'Improve server TTFB, enable page caching, and reduce blocking origin work.'
            );
        } elseif ($loadTimeMs > 2800) {
            $issues[] = $this->issue(
                'slow_page',
                'low',
                "Elevated response time ({$loadTimeMs} ms > 2800 ms).",
                'Optimize origin response latency and compression.'
            );
        }

        if ($statusCode >= 400 || $statusCode === 0) {
            $issues[] = $this->issue(
                $statusCode === 404 ? 'broken_link' : 'crawl_error',
                $statusCode >= 500 || $statusCode === 404 || $statusCode === 0 ? 'critical' : 'high',
                "Page returned HTTP status {$statusCode}.",
                'Restore a 200 OK response or redirect stale URLs cleanly.'
            );

            return [
                'url' => $pageUrl,
                'urlHash' => $urlHash,
                'finalUrl' => $finalUrl,
                'redirectHops' => $redirectHops,
                'statusCode' => $statusCode,
                'title' => null,
                'titlePixelWidth' => 0,
                'metaDescription' => null,
                'metaPixelWidth' => 0,
                'h1' => null,
                'headingsOutline' => ['h1Count' => 0, 'h2' => [], 'h3' => [], 'hierarchySkipped' => false],
                'canonicalUrl' => null,
                'canonicalStatus' => 'missing',
                'hreflang' => [],
                'robotsMeta' => $xRobots !== '' ? $xRobots : null,
                'isIndexable' => false,
                'isClientRendered' => false,
                'wordCount' => 0,
                'textHtmlRatio' => 0.0,
                'loadTimeMs' => $loadTimeMs,
                'depth' => $depth,
                'internalLinksCount' => 0,
                'externalLinksCount' => 0,
                'discoveredLinks' => [],
                'imagesTotal' => 0,
                'imagesMissingAlt' => 0,
                'schemaTypes' => [],
                'jsonLdErrors' => [],
                'openGraphComplete' => false,
                'contentHash' => hash('sha256', ''),
                'issues' => $issues,
            ];
        }

        $dom = $this->loadHtmlSafely($html);
        $xpath = new DOMXPath($dom);

        // Title & pixel width (Arial 20px)
        $title = $this->extractFirstText($xpath, '//title');
        $titlePx = $title !== null ? $this->measureArialPixelWidth($title, self::TITLE_FONT_PX) : 0;

        // Meta description & pixel width (Arial 14px)
        $metaDescription = $this->extractMetaContent($xpath, 'description');
        $metaPx = $metaDescription !== null ? $this->measureArialPixelWidth($metaDescription, self::META_FONT_PX) : 0;

        // Robots directives
        $robotsMetaRaw = $this->extractMetaContent($xpath, 'robots');
        $combinedRobots = trim(implode(', ', array_filter([$robotsMetaRaw, $xRobots])));
        $isIndexable = !str_contains(strtolower($combinedRobots), 'noindex');

        // Canonical URL
        $canonicalRaw = $this->extractLinkHref($xpath, 'canonical');
        $canonicalUrl = $canonicalRaw !== null ? $this->resolveUrlSafe($finalUrl, $canonicalRaw) : null;
        $canonicalStatus = $this->classifyCanonicalStatus($normalizedFinal, $canonicalUrl);

        // Hreflang
        $hreflangResult = $this->extractAndValidateHreflang($xpath, $finalUrl);

        // Headings outline: pick the first non-empty H1 (or nested image alt text) so empty logo H1 wrappers don't hide real headings
        $h1Nodes = $xpath->query('//h1');
        $h1Count = $h1Nodes !== false ? $h1Nodes->length : 0;
        $firstH1 = null;
        if ($h1Nodes !== false && $h1Nodes->length > 0) {
            foreach ($h1Nodes as $h1Node) {
                $candidate = $this->nodeTextWithSpaces($h1Node);
                if ($candidate !== '') {
                    $firstH1 = $candidate;
                    break;
                }
                if ($h1Node instanceof DOMElement) {
                    $altNodes = $h1Node->getElementsByTagName('img');
                    foreach ($altNodes as $imgNode) {
                        $alt = $this->collapseWhitespace($imgNode->getAttribute('alt'));
                        if ($alt !== '') {
                            $firstH1 = $alt;
                            break 2;
                        }
                    }
                }
            }
        }
        $h2List = $this->extractHeadingTexts($xpath, '//h2', 20);
        $h3List = $this->extractHeadingTexts($xpath, '//h3', 20);
        $hierarchySkipped = ($h1Count === 0 && count($h2List) > 0) || (count($h2List) === 0 && count($h3List) > 0);
        $headingsOutline = [
            'h1Count' => $h1Count,
            'h2' => $h2List,
            'h3' => $h3List,
            'hierarchySkipped' => $hierarchySkipped,
        ];

        // Viewport & OpenGraph
        $viewport = $this->extractMetaContent($xpath, 'viewport');
        $ogTitle = $this->extractMetaProperty($xpath, 'og:title');
        $ogDesc = $this->extractMetaProperty($xpath, 'og:description');
        $ogImage = $this->extractMetaProperty($xpath, 'og:image');
        $openGraphComplete = $ogTitle !== null && $ogDesc !== null && $ogImage !== null;

        // Structured Data (JSON-LD)
        $jsonLdResult = $this->extractJsonLd($xpath);

        // Links (internal/external + discovery)
        $linksResult = $this->extractLinks($xpath, $finalUrl);

        // Images
        $imagesResult = $this->extractImages($xpath, $finalUrl);

        // Visible body text & CSR/SPA guard
        $visibleText = $this->extractVisibleText($dom, $xpath);
        $wordCount = $this->countWords($visibleText);
        $htmlBytes = max(1, strlen($html));
        $textRatio = round((strlen($visibleText) / $htmlBytes) * 100, 2);
        $isClientRendered = $this->detectClientRenderedSpa($html, $wordCount, $h1Count);
        $contentHash = hash('sha256', strtolower($visibleText));

        // Deterministic issue evaluation
        if (!$isIndexable) {
            $issues[] = $this->issue(
                'noindex',
                'high',
                'Page has a noindex directive excluding it from search results.',
                'Remove noindex if this URL is intended to rank organically.'
            );
        }

        if ($title === null) {
            $issues[] = $this->issue('missing_title', 'critical', 'Page is missing a <title> tag.', 'Add a unique, descriptive 280–580px <title> targeting the primary query.');
        } elseif ($titlePx < self::TITLE_MIN_PX) {
            $issues[] = $this->issue('short_title', 'medium', "Title tag is narrow ({$titlePx}px < " . self::TITLE_MIN_PX . 'px at Arial 20px).', 'Expand the <title> with primary keyword and brand qualifier.');
        } elseif ($titlePx > self::TITLE_MAX_PX) {
            $issues[] = $this->issue('long_title', 'low', "Title tag exceeds SERP display budget ({$titlePx}px > " . self::TITLE_MAX_PX . 'px at Arial 20px).', 'Tighten the <title> below 580px so Google does not truncate key terms.');
        }

        if ($metaDescription === null) {
            $issues[] = $this->issue('missing_meta_description', 'medium', 'Page is missing a meta description.', 'Write an action-oriented meta description between 430px and 920px.');
        } elseif ($metaPx < self::META_MIN_PX) {
            $issues[] = $this->issue('short_meta_description', 'low', "Meta description is short ({$metaPx}px < " . self::META_MIN_PX . 'px at Arial 14px).', 'Expand the meta description to summarize key value and call to action.');
        } elseif ($metaPx > self::META_MAX_PX) {
            $issues[] = $this->issue('long_meta_description', 'low', "Meta description may truncate in SERPs ({$metaPx}px > " . self::META_MAX_PX . 'px at Arial 14px).', 'Trim the meta description under 920px.');
        }

        if ($isClientRendered) {
            $issues[] = $this->issue(
                'client_rendered_content',
                'medium',
                'Page renders primary content via client-side JavaScript (SPA mount detected).',
                'Pre-render or server-render critical H1, copy, and schema so crawlers do not miss body content.'
            );
        } else {
            if ($h1Count === 0) {
                $issues[] = $this->issue('missing_h1', 'high', 'Page has no <h1> heading.', 'Add one clear <h1> reflecting the page topic.');
            } elseif ($h1Count > 1) {
                $issues[] = $this->issue('multiple_h1', 'low', "Page contains {$h1Count} <h1> headings.", 'Use a single primary <h1> and demote secondary headings to <h2>.');
            }

            if ($wordCount < self::THIN_CONTENT_MIN_WORDS) {
                $issues[] = $this->issue(
                    'thin_content',
                    $wordCount < 100 ? 'high' : 'medium',
                    "Thin visible copy ({$wordCount} words < " . self::THIN_CONTENT_MIN_WORDS . ' words).',
                    'Add substantive, entity-rich copy answering searcher intent.'
                );
            }
        }

        if ($hierarchySkipped && !$isClientRendered) {
            $issues[] = $this->issue('heading_hierarchy_gap', 'low', 'Heading hierarchy skips levels (e.g. H3 before H2 or H2 without H1).', 'Maintain sequential H1 -> H2 -> H3 heading structure.');
        }

        if ($htmlBytes > 20480 && $textRatio < 8.0 && !$isClientRendered) {
            $issues[] = $this->issue('low_text_html_ratio', 'low', "Low text-to-HTML ratio ({$textRatio}% across " . round($htmlBytes / 1024, 1) . ' KB).', 'Reduce inline script/style bloat and streamline DOM markup.');
        }

        if ($canonicalUrl === null && $isIndexable) {
            $issues[] = $this->issue('missing_canonical', 'medium', 'Indexable page lacks a rel="canonical" link.', 'Add a self-referencing rel="canonical" URL.');
        } elseif ($canonicalStatus === 'external' || $canonicalStatus === 'invalid') {
            $issues[] = $this->issue('canonical_problem', 'high', "Canonical points externally or to an invalid URL ({$canonicalUrl}).", 'Verify canonical points to the preferred indexable URL.');
        }

        foreach ($hreflangResult['errors'] as $err) {
            $issues[] = $this->issue('hreflang_issue', 'medium', $err, 'Fix invalid or duplicate hreflang language-region annotations.');
        }

        if ($imagesResult['missingAlt'] > 0) {
            $issues[] = $this->issue(
                'image_alt_issue',
                'medium',
                "{$imagesResult['missingAlt']} of {$imagesResult['total']} image(s) lack descriptive alt attributes.",
                'Add concise alt text describing each meaningful image.'
            );
        }

        if ($viewport === null) {
            $issues[] = $this->issue('missing_viewport', 'medium', 'Page is missing a responsive <meta name="viewport"> tag.', 'Add <meta name="viewport" content="width=device-width, initial-scale=1">.');
        }

        if ($jsonLdResult['errors'] !== []) {
            $issues[] = $this->issue(
                'invalid_structured_data',
                'high',
                'Malformed JSON-LD detected: ' . implode('; ', array_slice($jsonLdResult['errors'], 0, 3)),
                'Fix JSON syntax errors and ensure every JSON-LD block defines @context and @type.'
            );
        } elseif ($jsonLdResult['types'] === [] && $isIndexable) {
            $issues[] = $this->issue(
                'missing_structured_data',
                'low',
                'No valid JSON-LD structured data found on this page.',
                'Add relevant Schema.org JSON-LD (e.g. Organization, LocalBusiness, Service, FAQPage).'
            );
        }

        if (!$openGraphComplete) {
            $issues[] = $this->issue('missing_open_graph', 'low', 'Incomplete Open Graph tags (og:title, og:description, og:image).', 'Add all core Open Graph tags for accurate link previews.');
        }

        $isHttps = str_starts_with(strtolower($finalUrl), 'https://');
        if ($isHttps && $imagesResult['hasInsecureHttpAssets']) {
            $issues[] = $this->issue('mixed_content', 'high', 'HTTPS page references insecure http:// image assets.', 'Upgrade asset references to HTTPS.');
        }

        return [
            'url' => $pageUrl,
            'urlHash' => $urlHash,
            'finalUrl' => $finalUrl,
            'redirectHops' => $redirectHops,
            'statusCode' => $statusCode,
            'title' => $title,
            'titlePixelWidth' => $titlePx,
            'metaDescription' => $metaDescription,
            'metaPixelWidth' => $metaPx,
            'h1' => $firstH1,
            'headingsOutline' => $headingsOutline,
            'canonicalUrl' => $canonicalUrl,
            'canonicalStatus' => $canonicalStatus,
            'hreflang' => $hreflangResult['entries'],
            'robotsMeta' => $combinedRobots !== '' ? $combinedRobots : null,
            'isIndexable' => $isIndexable,
            'isClientRendered' => $isClientRendered,
            'wordCount' => $wordCount,
            'textHtmlRatio' => $textRatio,
            'loadTimeMs' => $loadTimeMs,
            'depth' => $depth,
            'internalLinksCount' => $linksResult['internalCount'],
            'externalLinksCount' => $linksResult['externalCount'],
            'discoveredLinks' => $linksResult['discoveredInternalUrls'],
            'imagesTotal' => $imagesResult['total'],
            'imagesMissingAlt' => $imagesResult['missingAlt'],
            'schemaTypes' => $jsonLdResult['types'],
            'jsonLdErrors' => $jsonLdResult['errors'],
            'openGraphComplete' => $openGraphComplete,
            'contentHash' => $contentHash,
            'issues' => $issues,
        ];
    }

    /**
     * Post-crawl cross-page pass detecting canonical loops/chains, duplicate titles/metas,
     * and identical content_hash duplicate clusters across all analyzed pages in a crawl run.
     *
     * @param list<array<string, mixed>> $pages
     * @return array{duplicateClusters: int, canonicalLoops: int}
     */
    public function applyCrossPageDiagnostics(array &$pages): array
    {
        $canonicalByUrl = [];
        $contentGroups = [];
        $titleGroups = [];
        $metaGroups = [];

        foreach ($pages as $idx => $page) {
            $normFinal = $this->normalizeComparableUrl((string) ($page['finalUrl'] ?? $page['url']));
            if (!empty($page['canonicalUrl'])) {
                $canonicalByUrl[$normFinal] = $this->normalizeComparableUrl((string) $page['canonicalUrl']);
            }
            if (($page['wordCount'] ?? 0) >= 30 && !empty($page['contentHash'])) {
                $contentGroups[(string) $page['contentHash']][] = $idx;
            }
            if (!empty($page['title'])) {
                $titleGroups[strtolower((string) $page['title'])][] = $idx;
            }
            if (!empty($page['metaDescription'])) {
                $metaGroups[strtolower((string) $page['metaDescription'])][] = $idx;
            }
        }

        // Canonical chain / loop graph check
        $loops = 0;
        foreach ($pages as $idx => &$page) {
            $start = $this->normalizeComparableUrl((string) ($page['finalUrl'] ?? $page['url']));
            $curr = $canonicalByUrl[$start] ?? null;
            if ($curr === null || $curr === $start) {
                continue;
            }

            $visited = [$start => true];
            $hopCount = 0;
            $isLoop = false;
            while ($curr !== null && $hopCount < 10) {
                if (isset($visited[$curr])) {
                    $isLoop = true;
                    break;
                }
                $visited[$curr] = true;
                $next = $canonicalByUrl[$curr] ?? null;
                if ($next === null || $next === $curr) {
                    break;
                }
                $curr = $next;
                $hopCount++;
            }

            if ($isLoop) {
                $loops++;
                $page['canonicalStatus'] = 'loop';
                $page['issues'][] = $this->issue(
                    'canonical_problem',
                    'critical',
                    "Canonical loop detected starting at {$start}.",
                    'Break the circular rel="canonical" chain so canonicals terminate at one authoritative URL.'
                );
            } elseif ($hopCount >= 1) {
                $page['canonicalStatus'] = 'chain';
                $page['issues'][] = $this->issue(
                    'canonical_problem',
                    'high',
                    'Canonical chain detected (A -> B -> C); canonical target redirects or canonicalizes elsewhere.',
                    'Update rel="canonical" on each page to point directly to the final canonical URL.'
                );
            }
        }
        unset($page);

        // Duplicate content_hash clusters
        $dupClusters = 0;
        foreach ($contentGroups as $hash => $indices) {
            if (count($indices) < 2) {
                continue;
            }
            $dupClusters++;
            $clusterSize = count($indices);
            foreach ($indices as $idx) {
                $pages[$idx]['issues'][] = $this->issue(
                    'near_duplicate_content',
                    'high',
                    "Duplicate content hash ({$hash}) shared with " . ($clusterSize - 1) . ' other crawled page(s).',
                    'Differentiate page copy or consolidate duplicate pages with rel="canonical".'
                );
            }
        }

        foreach ($titleGroups as $indices) {
            if (count($indices) < 2) {
                continue;
            }
            foreach ($indices as $idx) {
                $pages[$idx]['issues'][] = $this->issue(
                    'duplicate_title',
                    'medium',
                    'Title tag is duplicated across ' . count($indices) . ' pages.',
                    'Write a unique title tag tailored to each page.'
                );
            }
        }

        foreach ($metaGroups as $indices) {
            if (count($indices) < 2) {
                continue;
            }
            foreach ($indices as $idx) {
                $pages[$idx]['issues'][] = $this->issue(
                    'duplicate_meta_description',
                    'low',
                    'Meta description is duplicated across ' . count($indices) . ' pages.',
                    'Differentiate meta descriptions per landing page.'
                );
            }
        }

        return [
            'duplicateClusters' => $dupClusters,
            'canonicalLoops' => $loops,
        ];
    }

    /**
     * Deterministic page-normalized SEO health score (0–100).
     * Uses smooth exponential decay normalized by crawled page count so normal multi-page
     * WordPress/marketing sites do not falsely collapse to 0/100 from repeated minor notices,
     * while critical issues and broken single-page sites are still penalized heavily.
     *
     * @param list<array<string, mixed>> $issues
     */
    public function scoreFromIssues(array $issues, int $pagesCrawled = 1): int
    {
        $weights = [
            'critical' => 8.0,
            'high' => 3.0,
            'medium' => 1.2,
            'low' => 0.35,
            'info' => 0.0,
        ];
        $weighted = 0.0;

        foreach ($issues as $issue) {
            $status = (string) ($issue['status'] ?? 'open');
            $severity = (string) ($issue['severity'] ?? 'low');
            if ($status === 'resolved' || $status === 'pass' || $severity === 'info') {
                continue;
            }
            $weighted += $weights[$severity] ?? 0.35;
        }

        if ($weighted <= 0.0) {
            return 100;
        }

        $pages = max(1, $pagesCrawled);
        $denominator = 18.0 + ($pages * 4.5);
        return (int) max(1, min(100, round(100.0 * exp(-$weighted / $denominator))));
    }

    /**
     * @return array<string, string>
     */
    private function issue(string $checkType, string $severity, string $description, string $recommendation): array
    {
        return [
            'id' => substr(hash('sha256', $checkType . '|' . $severity . '|' . $description), 0, 16),
            'checkType' => $checkType,
            'severity' => $severity,
            'status' => 'open',
            'description' => $description,
            'recommendation' => $recommendation,
        ];
    }

    private function loadHtmlSafely(string $html): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $safeHtml = trim($html) !== '' ? $html : '<!doctype html><html><body></body></html>';

        if (!str_contains(strtolower($safeHtml), '<?xml encoding')) {
            $safeHtml = '<?xml encoding="UTF-8" ?>' . $safeHtml;
        }
        $dom->loadHTML($safeHtml, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $dom;
    }

    private function extractFirstText(DOMXPath $xpath, string $query): ?string
    {
        $nodes = $xpath->query($query);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }
        $text = $this->collapseWhitespace($nodes->item(0)?->textContent ?? '');
        return $text !== '' ? $text : null;
    }

    private function extractMetaContent(DOMXPath $xpath, string $name): ?string
    {
        $nodes = $xpath->query('//meta[@name]');
        if ($nodes === false) {
            return null;
        }
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement && strtolower(trim($node->getAttribute('name'))) === strtolower($name)) {
                $content = $this->collapseWhitespace($node->getAttribute('content'));
                return $content !== '' ? $content : null;
            }
        }
        return null;
    }

    private function extractMetaProperty(DOMXPath $xpath, string $property): ?string
    {
        $nodes = $xpath->query('//meta[@property]');
        if ($nodes === false) {
            return null;
        }
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement && strtolower(trim($node->getAttribute('property'))) === strtolower($property)) {
                $content = $this->collapseWhitespace($node->getAttribute('content'));
                return $content !== '' ? $content : null;
            }
        }
        return null;
    }

    private function extractLinkHref(DOMXPath $xpath, string $relValue): ?string
    {
        $nodes = $xpath->query('//link[@rel][@href]');
        if ($nodes === false) {
            return null;
        }
        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $rels = preg_split('/\s+/', strtolower(trim($node->getAttribute('rel')))) ?: [];
            if (in_array(strtolower($relValue), $rels, true)) {
                $href = trim($node->getAttribute('href'));
                if ($href !== '') {
                    return $href;
                }
            }
        }
        return null;
    }

    /**
     * @return list<string>
     */
    private function extractHeadingTexts(DOMXPath $xpath, string $query, int $limit): array
    {
        $nodes = $xpath->query($query);
        if ($nodes === false) {
            return [];
        }
        $out = [];
        foreach ($nodes as $node) {
            $text = $this->collapseWhitespace($node->textContent ?? '');
            if ($text !== '') {
                $out[] = substr($text, 0, 200);
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * @return array{entries: list<array{hreflang: string, href: string}>, errors: list<string>}
     */
    private function extractAndValidateHreflang(DOMXPath $xpath, string $baseUrl): array
    {
        $nodes = $xpath->query('//link[@rel][@hreflang]');
        if ($nodes === false) {
            return ['entries' => [], 'errors' => []];
        }

        $entries = [];
        $errors = [];
        $seenCodes = [];

        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $rels = preg_split('/\s+/', strtolower(trim($node->getAttribute('rel')))) ?: [];
            if (!in_array('alternate', $rels, true)) {
                continue;
            }
            $code = strtolower(trim($node->getAttribute('hreflang')));
            $rawHref = trim($node->getAttribute('href'));
            if ($code === '') {
                continue;
            }

            if ($code !== 'x-default' && preg_match('/^[a-z]{2,3}(?:-[a-z]{2}|-[a-z0-9]{4,8})?$/i', $code) !== 1) {
                $errors[] = "Invalid hreflang code '{$code}'";
            }
            if (isset($seenCodes[$code])) {
                $errors[] = "Duplicate hreflang annotation for '{$code}'";
            }
            $seenCodes[$code] = true;

            $resolved = $rawHref !== '' ? $this->resolveUrlSafe($baseUrl, $rawHref) : null;
            if ($resolved === null) {
                $errors[] = "Hreflang '{$code}' has missing or invalid href";
            }
            $entries[] = [
                'hreflang' => $code,
                'href' => $resolved ?? $rawHref,
            ];
        }

        return ['entries' => $entries, 'errors' => $errors];
    }

    /**
     * @return array{types: list<string>, errors: list<string>}
     */
    private function extractJsonLd(DOMXPath $xpath): array
    {
        $nodes = $xpath->query('//script[@type]');
        if ($nodes === false) {
            return ['types' => [], 'errors' => []];
        }

        $types = [];
        $errors = [];
        $idx = 0;

        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if (strtolower(trim($node->getAttribute('type'))) !== 'application/ld+json') {
                continue;
            }
            $idx++;
            $raw = trim($node->textContent ?? '');
            if ($raw === '') {
                $errors[] = "Empty JSON-LD block #{$idx}";
                continue;
            }

            try {
                $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($decoded)) {
                    $errors[] = "JSON-LD block #{$idx} must decode to an object or array";
                    continue;
                }
                $extracted = $this->collectSchemaTypes($decoded);
                if ($extracted === []) {
                    $errors[] = "JSON-LD block #{$idx} lacks a Schema.org @type declaration";
                } else {
                    foreach ($extracted as $t) {
                        $types[] = $t;
                    }
                }
            } catch (JsonException $e) {
                $errors[] = "JSON-LD block #{$idx} syntax error: " . $e->getMessage();
            }
        }

        return [
            'types' => array_values(array_unique($types)),
            'errors' => $errors,
        ];
    }

    /**
     * @param array<mixed, mixed> $node
     * @return list<string>
     */
    private function collectSchemaTypes(array $node): array
    {
        $types = [];
        if (isset($node['@type'])) {
            $val = $node['@type'];
            if (is_string($val) && trim($val) !== '') {
                $types[] = trim($val);
            } elseif (is_array($val)) {
                foreach ($val as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $types[] = trim($item);
                    }
                }
            }
        }
        if (isset($node['@graph']) && is_array($node['@graph'])) {
            foreach ($node['@graph'] as $child) {
                if (is_array($child)) {
                    foreach ($this->collectSchemaTypes($child) as $t) {
                        $types[] = $t;
                    }
                }
            }
        }
        if (array_is_list($node)) {
            foreach ($node as $item) {
                if (is_array($item)) {
                    foreach ($this->collectSchemaTypes($item) as $t) {
                        $types[] = $t;
                    }
                }
            }
        }
        return $types;
    }

    /**
     * @return array{internalCount: int, externalCount: int, discoveredInternalUrls: list<string>}
     */
    private function extractLinks(DOMXPath $xpath, string $baseUrl): array
    {
        $nodes = $xpath->query('//a[@href]');
        if ($nodes === false) {
            return ['internalCount' => 0, 'externalCount' => 0, 'discoveredInternalUrls' => []];
        }

        $baseHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        $baseBare = preg_replace('/^www\./', '', $baseHost) ?? $baseHost;

        $internalCount = 0;
        $externalCount = 0;
        $discovered = [];

        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $rawHref = trim($node->getAttribute('href'));
            if ($rawHref === '' || str_starts_with($rawHref, '#') || preg_match('/^(?:mailto|tel|javascript|data):/i', $rawHref) === 1) {
                continue;
            }
            $resolved = $this->resolveUrlSafe($baseUrl, $rawHref);
            if ($resolved === null) {
                continue;
            }
            $linkHost = strtolower((string) parse_url($resolved, PHP_URL_HOST));
            $linkBare = preg_replace('/^www\./', '', $linkHost) ?? $linkHost;
            if ($linkBare === $baseBare) {
                $internalCount++;
                $cleanUrl = $this->normalizeComparableUrl($resolved);
                if (!isset($discovered[$cleanUrl]) && !preg_match('/\.(?:pdf|jpg|jpeg|png|gif|webp|svg|zip|css|js)$/i', parse_url($cleanUrl, PHP_URL_PATH) ?? '')) {
                    $discovered[$cleanUrl] = $cleanUrl;
                }
            } else {
                $externalCount++;
            }
        }

        return [
            'internalCount' => $internalCount,
            'externalCount' => $externalCount,
            'discoveredInternalUrls' => array_values($discovered),
        ];
    }

    /**
     * @return array{total: int, missingAlt: int, hasInsecureHttpAssets: bool}
     */
    private function extractImages(DOMXPath $xpath, string $baseUrl): array
    {
        $nodes = $xpath->query('//img');
        if ($nodes === false) {
            return ['total' => 0, 'missingAlt' => 0, 'hasInsecureHttpAssets' => false];
        }

        $total = 0;
        $missingAlt = 0;
        $hasInsecure = false;

        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $total++;
            $alt = trim($node->getAttribute('alt'));
            $isDecorative = strtolower(trim($node->getAttribute('role'))) === 'presentation'
                || strtolower(trim($node->getAttribute('aria-hidden'))) === 'true';
            if ($alt === '' && !$isDecorative) {
                $missingAlt++;
            }
            $src = trim($node->getAttribute('src'));
            if ($src !== '' && str_starts_with(strtolower($src), 'http://')) {
                $hasInsecure = true;
            }
        }

        return [
            'total' => $total,
            'missingAlt' => $missingAlt,
            'hasInsecureHttpAssets' => $hasInsecure,
        ];
    }

    /**
     * Extracts clean normalized visible body text (stripping scripts, styles, SVGs, templates).
     */
    public function extractCleanBodyText(string $html): string
    {
        $dom = $this->loadHtmlSafely($html);
        return $this->extractVisibleText($dom, new DOMXPath($dom));
    }

    private function extractVisibleText(DOMDocument $dom, DOMXPath $xpath): string
    {
        $bodyNodes = $xpath->query('//body');
        if ($bodyNodes === false || $bodyNodes->length === 0) {
            return '';
        }
        $bodyClone = $bodyNodes->item(0)?->cloneNode(true);
        if (!$bodyClone instanceof DOMNode) {
            return '';
        }

        $tempDoc = new DOMDocument('1.0', 'UTF-8');
        $imported = $tempDoc->importNode($bodyClone, true);
        $tempDoc->appendChild($imported);
        $tempXpath = new DOMXPath($tempDoc);

        $stripNodes = $tempXpath->query('//script|//style|//noscript|//svg|//template');
        if ($stripNodes !== false) {
            $toRemove = [];
            foreach ($stripNodes as $n) {
                $toRemove[] = $n;
            }
            foreach ($toRemove as $n) {
                $n->parentNode?->removeChild($n);
            }
        }

        return $this->collapseWhitespace($tempDoc->textContent ?? '');
    }

    private function detectClientRenderedSpa(string $html, int $wordCount, int $h1Count): bool
    {
        if ($wordCount >= 40 || $h1Count > 0) {
            return false;
        }
        return preg_match('/id=["\'](?:root|app|__next)["\']/i', $html) === 1
            && preg_match('/<script[^>]+src=/i', $html) === 1;
    }

    private function classifyCanonicalStatus(string $normalizedPageUrl, ?string $canonicalUrl): string
    {
        if ($canonicalUrl === null) {
            return 'missing';
        }
        $normCanon = $this->normalizeComparableUrl($canonicalUrl);
        if ($normCanon === $normalizedPageUrl) {
            return 'self';
        }
        $pageHost = strtolower((string) parse_url($normalizedPageUrl, PHP_URL_HOST));
        $canonHost = strtolower((string) parse_url($normCanon, PHP_URL_HOST));
        if ($pageHost !== $canonHost) {
            return 'external';
        }
        return 'mismatch';
    }

    private function resolveUrlSafe(string $baseUrl, string $href): ?string
    {
        $clean = trim($href);
        if ($clean === '') {
            return null;
        }
        if (str_starts_with($clean, '//')) {
            $scheme = (string) parse_url($baseUrl, PHP_URL_SCHEME);
            $clean = ($scheme !== '' ? $scheme : 'https') . ':' . $clean;
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $clean) === 1) {
            $scheme = strtolower((string) parse_url($clean, PHP_URL_SCHEME));
            return in_array($scheme, ['http', 'https'], true) ? $clean : null;
        }

        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $origin = "{$scheme}://{$host}{$port}";

        if (str_starts_with($clean, '/')) {
            return $origin . $clean;
        }
        if (str_starts_with($clean, '?')) {
            return $origin . ((string) ($parts['path'] ?? '/')) . $clean;
        }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($parts['path'] ?? '/')) ?? '/';
        return $origin . $dir . $clean;
    }

    private function normalizeComparableUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host'])) {
            return strtolower(trim($url));
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) && !in_array((int) $parts['port'], [80, 443], true)
            ? ':' . (int) $parts['port']
            : '';
        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    private function nodeTextWithSpaces(DOMNode $node): string
    {
        $parts = [];
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $parts[] = (string) $child->nodeValue;
            } elseif ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if ($tag === 'br' || in_array($tag, ['div', 'p', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                    $parts[] = ' ' . $this->nodeTextWithSpaces($child) . ' ';
                } elseif (!in_array($tag, ['script', 'style', 'noscript', 'svg'], true)) {
                    $parts[] = $this->nodeTextWithSpaces($child);
                }
            }
        }
        return $this->collapseWhitespace(implode('', $parts));
    }

    private function collapseWhitespace(string $text): string
    {
        return trim((string) (preg_replace('/\s+/u', ' ', $text) ?? ''));
    }

    private function countWords(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $matches = preg_match_all('/[\p{L}\p{N}]+/u', $text);
        return $matches === false ? 0 : $matches;
    }
}

<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Core\HttpException;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use Throwable;

final class SerpGapAnalyzer
{
    private const STOP_WORDS = [
        'a', 'about', 'above', 'after', 'again', 'all', 'also', 'am', 'an', 'and', 'any', 'are', 'as', 'at',
        'be', 'because', 'been', 'before', 'being', 'between', 'both', 'but', 'by', 'can', 'could', 'did', 'do',
        'does', 'doing', 'down', 'during', 'each', 'few', 'for', 'from', 'further', 'get', 'got', 'had', 'has',
        'have', 'having', 'he', 'her', 'here', 'hers', 'him', 'his', 'how', 'if', 'in', 'into', 'is', 'it', 'its',
        'just', 'like', 'more', 'most', 'my', 'no', 'nor', 'not', 'now', 'of', 'off', 'on', 'once', 'only', 'or',
        'other', 'our', 'ours', 'out', 'over', 'own', 'page', 'same', 'she', 'should', 'so', 'some', 'such', 'than',
        'that', 'the', 'their', 'them', 'then', 'there', 'these', 'they', 'this', 'those', 'through', 'to', 'too',
        'under', 'until', 'up', 'very', 'was', 'we', 'were', 'what', 'when', 'where', 'which', 'while', 'who',
        'why', 'will', 'with', 'you', 'your', 'yours',
    ];

    public function __construct(
        private readonly SafeHttpClient $http = new SafeHttpClient(),
        private readonly DomAnalyzer $dom = new DomAnalyzer(),
        private readonly ?DataForSeoClient $dataForSeo = null,
    ) {
    }

    /**
     * Fetches Top-5 ranking organic pages (with SSRF checks) + optional client targetUrl
     * and computes numerical IQR, heading/link benchmarks, format classification, missing schema @types,
     * and consensus >=3-of-5 NLP bigrams/trigrams/entities.
     *
     * @param list<string> $competitorUrls
     * @return array<string, mixed>
     */
    public function analyze(
        string $keyword,
        int $locationCode = 2036,
        string $languageCode = 'en',
        ?string $targetUrl = null,
        array $competitorUrls = []
    ): array {
        $resolvedTop5 = $this->resolveTop5Urls($keyword, $locationCode, $languageCode, $competitorUrls);
        if ($resolvedTop5 === []) {
            throw new HttpException(422, 'no_competitors_found', 'No public Top-5 organic competitor URLs available for gap analysis.');
        }

        $urlsToFetch = $resolvedTop5;
        if ($targetUrl !== null && trim($targetUrl) !== '') {
            $urlsToFetch[] = trim($targetUrl);
        }

        // Security guard: validate every URL before curl_multi batching
        $validatedUrls = [];
        foreach ($urlsToFetch as $u) {
            $validatedUrls[] = $this->http->validateUrl($u)['normalizedUrl'];
        }
        $normalizedTarget = $targetUrl !== null && trim($targetUrl) !== ''
            ? $this->http->validateUrl(trim($targetUrl))['normalizedUrl']
            : null;

        $responses = $this->http->fetchBatch($validatedUrls, 2);

        $competitorProfiles = [];
        $targetProfile = null;
        $competitorTexts = [];
        $targetText = '';

        foreach ($responses as $resp) {
            if (($resp['ok'] ?? false) !== true || (int) ($resp['statusCode'] ?? 0) >= 400) {
                continue;
            }
            $finalUrl = (string) ($resp['finalUrl'] ?? $resp['url']);
            $origUrl = (string) ($resp['url'] ?? $finalUrl);
            $html = (string) ($resp['body'] ?? '');

            $analysis = $this->dom->analyze($origUrl, $finalUrl, (int) ($resp['statusCode'] ?? 200), $html);
            $cleanText = $this->dom->extractCleanBodyText($html);
            unset($html);

            $headings = is_array($analysis['headingsOutline'] ?? null) ? $analysis['headingsOutline'] : [];
            $headingDepth = (int) ($headings['h1Count'] ?? 0)
                + count($headings['h2'] ?? [])
                + count($headings['h3'] ?? []);

            $profile = [
                'url' => $finalUrl,
                'title' => $analysis['title'],
                'wordCount' => (int) $analysis['wordCount'],
                'headingDepth' => $headingDepth,
                'h2Headings' => array_slice(is_array($headings['h2'] ?? null) ? $headings['h2'] : [], 0, 12),
                'internalLinksCount' => (int) $analysis['internalLinksCount'],
                'externalLinksCount' => (int) $analysis['externalLinksCount'],
                'schemaTypes' => is_array($analysis['schemaTypes'] ?? null) ? $analysis['schemaTypes'] : [],
                'pageFormat' => $this->classifyPageFormat($finalUrl, (string) ($analysis['title'] ?? ''), $headings['h2'] ?? [], $analysis['schemaTypes'] ?? []),
            ];

            $isTarget = $normalizedTarget !== null && (
                rtrim(strtolower($origUrl), '/') === rtrim(strtolower($normalizedTarget), '/')
                || rtrim(strtolower($finalUrl), '/') === rtrim(strtolower($normalizedTarget), '/')
            );

            if ($isTarget && $targetProfile === null) {
                $targetProfile = $profile;
                $targetText = $cleanText;
            } else {
                $competitorProfiles[] = $profile;
                $competitorTexts[] = $cleanText;
            }
        }

        if ($competitorProfiles === []) {
            throw new HttpException(502, 'serp_fetch_failed', 'Unable to fetch and analyze Top-5 competitor pages.');
        }

        // Numerical IQR benchmarks
        $wordCounts = array_map(static fn (array $p): int => (int) $p['wordCount'], $competitorProfiles);
        $headingDepths = array_map(static fn (array $p): int => (int) $p['headingDepth'], $competitorProfiles);
        $internalLinks = array_map(static fn (array $p): int => (int) $p['internalLinksCount'], $competitorProfiles);

        $wordP25 = (int) round($this->percentile($wordCounts, 25.0));
        $wordMedian = (int) round($this->percentile($wordCounts, 50.0));
        $wordP75 = (int) round($this->percentile($wordCounts, 75.0));
        $medianHeadingDepth = (int) round($this->percentile($headingDepths, 50.0));
        $medianInternalLinks = (int) round($this->percentile($internalLinks, 50.0));

        $targetWords = $targetProfile !== null ? (int) $targetProfile['wordCount'] : null;
        $targetHeadings = $targetProfile !== null ? (int) $targetProfile['headingDepth'] : null;
        $targetInternal = $targetProfile !== null ? (int) $targetProfile['internalLinksCount'] : null;

        $wordCountAssessment = 'no_target_url';
        if ($targetWords !== null) {
            if ($targetWords < $wordP25) {
                $wordCountAssessment = 'under_iqr';
            } elseif ($targetWords > $wordP75) {
                $wordCountAssessment = 'above_iqr';
            } else {
                $wordCountAssessment = 'within_iqr';
            }
        }

        $internalLinkRatio = $targetInternal !== null
            ? round($targetInternal / max(1, $medianInternalLinks), 2)
            : null;

        // Dominant SERP page format
        $formatVotes = [];
        foreach ($competitorProfiles as $p) {
            $fmt = (string) $p['pageFormat'];
            $formatVotes[$fmt] = ($formatVotes[$fmt] ?? 0) + 1;
        }
        arsort($formatVotes);
        $dominantFormat = (string) array_key_first($formatVotes);

        // Consensus Schema.org @type gap
        $schemaCounts = [];
        foreach ($competitorProfiles as $p) {
            foreach (array_unique($p['schemaTypes']) as $type) {
                $schemaCounts[(string) $type] = ($schemaCounts[(string) $type] ?? 0) + 1;
            }
        }
        arsort($schemaCounts);
        $schemaThreshold = count($competitorProfiles) >= 3 ? 2 : 1;
        $recommendedSchemas = [];
        foreach ($schemaCounts as $type => $cnt) {
            if ($cnt >= $schemaThreshold) {
                $recommendedSchemas[] = (string) $type;
            }
        }
        $targetSchemas = $targetProfile !== null ? $targetProfile['schemaTypes'] : [];
        $missingSchemaTypes = array_values(array_diff($recommendedSchemas, $targetSchemas));

        // NLP Bigrams / Trigrams & Named Entities appearing in >= 3 of Top-5 competitors (scaled if < 5 live fetches)
        $minCompetitorDf = count($competitorTexts) >= 4 ? 3 : max(2, (int) ceil(count($competitorTexts) * 0.6));
        if (count($competitorTexts) === 1) {
            $minCompetitorDf = 1;
        }

        $docFreq = [];
        foreach ($competitorTexts as $text) {
            $candidates = $this->extractPhrasesAndEntities($text);
            foreach (array_keys($candidates) as $phrase) {
                $docFreq[$phrase] = ($docFreq[$phrase] ?? 0) + 1;
            }
        }

        $consensus = [];
        foreach ($docFreq as $phrase => $df) {
            if ($df >= $minCompetitorDf) {
                $consensus[$phrase] = $df;
            }
        }
        arsort($consensus);

        $targetLower = strtolower($targetText);
        $mustCoverEntities = [];
        $coveredEntities = [];
        foreach (array_slice(array_keys($consensus), 0, 25) as $entity) {
            $entry = [
                'term' => $entity,
                'competitorCount' => $consensus[$entity],
                'outOf' => count($competitorTexts),
            ];
            if ($targetText === '' || !str_contains($targetLower, strtolower($entity))) {
                $mustCoverEntities[] = $entry;
            } else {
                $coveredEntities[] = $entry;
            }
        }

        return [
            'keyword' => $keyword,
            'locationCode' => $locationCode,
            'languageCode' => $languageCode,
            'competitorsAnalyzed' => count($competitorProfiles),
            'wordCountBenchmarks' => [
                'p25' => $wordP25,
                'median' => $wordMedian,
                'p75' => $wordP75,
                'recommendedMin' => $wordP25,
                'recommendedMax' => $wordP75,
                'targetWordCount' => $targetWords,
                'assessment' => $wordCountAssessment,
            ],
            'structureBenchmarks' => [
                'medianHeadingDepth' => $medianHeadingDepth,
                'targetHeadingDepth' => $targetHeadings,
                'medianInternalLinks' => $medianInternalLinks,
                'targetInternalLinks' => $targetInternal,
                'internalLinkRatio' => $internalLinkRatio,
            ],
            'dominant_page_format' => $dominantFormat,
            'dominantPageFormat' => $dominantFormat,
            'recommendedSchemaTypes' => $recommendedSchemas,
            'missing_schema_types' => $missingSchemaTypes,
            'missingSchemaTypes' => $missingSchemaTypes,
            'must_cover_entities' => $mustCoverEntities,
            'mustCoverEntities' => $mustCoverEntities,
            'coveredEntities' => $coveredEntities,
            'competitors' => $competitorProfiles,
            'targetPage' => $targetProfile,
        ];
    }

    /**
     * @param list<string> $explicitUrls
     * @return list<string>
     */
    private function resolveTop5Urls(string $keyword, int $locationCode, string $languageCode, array $explicitUrls): array
    {
        $clean = [];
        foreach ($explicitUrls as $u) {
            $t = trim((string) $u);
            if ($t !== '') {
                $clean[] = $t;
            }
        }
        if ($clean !== []) {
            return array_slice(array_values(array_unique($clean)), 0, 5);
        }

        if ($this->dataForSeo === null) {
            return [];
        }

        $res = $this->dataForSeo->researchKeywords([$keyword], $locationCode, $languageCode, true);
        $topSerp = $res['keywords'][0]['topSerp'] ?? [];
        $urls = [];
        foreach ($topSerp as $item) {
            if (!empty($item['url'])) {
                $urls[] = (string) $item['url'];
            }
            if (count($urls) >= 5) {
                break;
            }
        }
        return $urls;
    }

    /**
     * @param list<int|float> $values
     */
    private function percentile(array $values, float $pct): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values, SORT_NUMERIC);
        $n = count($values);
        if ($n === 1) {
            return (float) $values[0];
        }
        $rank = ($pct / 100.0) * ($n - 1);
        $lower = (int) floor($rank);
        $upper = (int) ceil($rank);
        $weight = $rank - $lower;
        return (float) $values[$lower] + ($weight * ((float) $values[$upper] - (float) $values[$lower]));
    }

    /**
     * @param list<string> $h2Headings
     * @param list<string> $schemaTypes
     */
    private function classifyPageFormat(string $url, string $title, array $h2Headings, array $schemaTypes): string
    {
        $hay = strtolower($url . ' ' . $title . ' ' . implode(' ', $h2Headings));
        $schemas = array_map('strtolower', $schemaTypes);

        if (in_array('product', $schemas, true) || in_array('offer', $schemas, true)
            || preg_match('#/(product|shop|category|cart|pricing)\b#', strtolower($url)) === 1) {
            return 'product_or_category';
        }
        if (preg_match('/\b(best\s+\d+|top\s+\d+|vs\.?|comparison|review|alternatives)\b/', $hay) === 1) {
            return 'listicle_comparison';
        }
        if (in_array('how-to', $schemas, true) || in_array('howto', $schemas, true) || in_array('article', $schemas, true)
            || preg_match('/\b(guide|how to|checklist|tips|tutorial|what is)\b/', $hay) === 1) {
            return 'guide_or_article';
        }
        if (in_array('localbusiness', $schemas, true) || in_array('service', $schemas, true)
            || preg_match('/\b(service|services|booking|quote|near me|clinic|agency)\b/', $hay) === 1) {
            return 'service_or_landing';
        }
        return 'guide_or_article';
    }

    /**
     * Extracts normalized NLP bigrams, trigrams, and capitalized multi-word entities from visible copy.
     *
     * @return array<string, true>
     */
    private function extractPhrasesAndEntities(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $stopLookup = array_flip(self::STOP_WORDS);
        $found = [];

        // Named multi-word capitalized entities (e.g. "Google Search Console", "Paint Protection")
        if (preg_match_all('/\b[A-Z][a-zA-Z0-9]+(?:\s+[A-Z][a-zA-Z0-9]+){1,2}\b/u', $text, $entMatches) > 0) {
            foreach ($entMatches[0] as $ent) {
                $cleanEnt = strtolower(trim((string) preg_replace('/\s+/', ' ', $ent)));
                $parts = explode(' ', $cleanEnt);
                $nonStop = array_filter($parts, static fn (string $w): bool => !isset($stopLookup[$w]) && strlen($w) >= 2);
                if (count($nonStop) >= 2) {
                    $found[$cleanEnt] = true;
                }
            }
        }

        // Tokenize clean lowercase alphanumeric words for bigrams & trigrams
        $normalized = strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '');
        $tokens = preg_split('/\s+/u', trim($normalized), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens)) {
            return $found;
        }

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $w1 = $tokens[$i];
            if (strlen($w1) < 3 || isset($stopLookup[$w1]) || is_numeric($w1)) {
                continue;
            }
            if ($i + 1 < $count) {
                $w2 = $tokens[$i + 1];
                if (strlen($w2) >= 3 && !isset($stopLookup[$w2]) && !is_numeric($w2)) {
                    $found["{$w1} {$w2}"] = true;
                    if ($i + 2 < $count) {
                        $w3 = $tokens[$i + 2];
                        if (strlen($w3) >= 3 && !isset($stopLookup[$w3]) && !is_numeric($w3)) {
                            $found["{$w1} {$w2} {$w3}"] = true;
                        }
                    }
                }
            }
        }

        return $found;
    }
}

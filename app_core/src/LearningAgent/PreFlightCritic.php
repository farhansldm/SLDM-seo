<?php

declare(strict_types=1);

namespace App\LearningAgent;

use App\Crawler\DomAnalyzer;
use JsonException;

final class PreFlightCritic
{
    public const MIN_PASS_SCORE = 90;
    public const MAX_KEYWORD_DENSITY_PCT = 2.5;
    public const MIN_ENTITY_COVERAGE_RATIO = 0.80;

    public function __construct(
        private readonly DomAnalyzer $dom = new DomAnalyzer(),
    ) {
    }

    /**
     * Runs all 5 hard deterministic pre-flight gates on an agent draft against ground-truth $serpContext.
     *
     * @param array<string, mixed> $serpContext
     * @param array<string, mixed> $draftOutput
     * @return array{
     *   score: int,
     *   passed: bool,
     *   gates: array<string, array{passed: bool, details: string}>,
     *   failures: list<array{gate: string, code: string, message: string}>,
     *   metrics: array<string, mixed>
     * }
     */
    public function validate(array $serpContext, array $draftOutput): array
    {
        $failures = [];
        $gates = [];

        $primaryKw = trim((string) ($serpContext['primaryKeyword'] ?? $serpContext['keyword'] ?? ''));

        // -----------------------------------------------------------------
        // Gate 1: Title (280-580px + stem) & Meta Description (430-920px)
        // -----------------------------------------------------------------
        $title = trim((string) ($draftOutput['title'] ?? ''));
        $meta = trim((string) ($draftOutput['metaDescription'] ?? ''));
        $titlePx = $this->dom->measureArialPixelWidth($title, DomAnalyzer::TITLE_FONT_PX);
        $metaPx = $this->dom->measureArialPixelWidth($meta, DomAnalyzer::META_FONT_PX);

        $gate1Errors = [];
        if ($title === '' || $titlePx < DomAnalyzer::TITLE_MIN_PX || $titlePx > DomAnalyzer::TITLE_MAX_PX) {
            $gate1Errors[] = sprintf(
                'Title pixel width is %dpx at Arial 20px (required %dpx-%dpx).',
                $titlePx,
                DomAnalyzer::TITLE_MIN_PX,
                DomAnalyzer::TITLE_MAX_PX
            );
        }
        if ($primaryKw !== '' && !$this->containsKeywordStem($title, $primaryKw)) {
            $gate1Errors[] = "Title '{$title}' does not contain primary keyword stem '{$primaryKw}'.";
        }
        if ($meta === '' || $metaPx < DomAnalyzer::META_MIN_PX || $metaPx > DomAnalyzer::META_MAX_PX) {
            $gate1Errors[] = sprintf(
                'Meta description pixel width is %dpx at Arial 14px (required %dpx-%dpx).',
                $metaPx,
                DomAnalyzer::META_MIN_PX,
                DomAnalyzer::META_MAX_PX
            );
        } elseif (preg_match('/(\.\.\.|…)\s*$/u', $meta) === 1) {
            $gate1Errors[] = 'Meta description appears truncated with ellipsis; write a complete sentence.';
        }
        if ($gate1Errors !== []) {
            foreach ($gate1Errors as $msg) {
                $failures[] = ['gate' => 'pixel_widths', 'code' => 'pixel_or_stem_violation', 'message' => $msg];
            }
            $gates['pixel_widths'] = ['passed' => false, 'details' => implode(' ', $gate1Errors)];
        } else {
            $gates['pixel_widths'] = ['passed' => true, 'details' => "Title {$titlePx}px, Meta {$metaPx}px OK."];
        }

        // -----------------------------------------------------------------
        // Gate 2: Zero-Hallucination Metric & Target DOM Claims Audit
        // -----------------------------------------------------------------
        $gate2Errors = $this->auditZeroHallucination($serpContext, $draftOutput);
        if ($gate2Errors !== []) {
            foreach ($gate2Errors as $msg) {
                $failures[] = ['gate' => 'zero_hallucination', 'code' => 'hallucinated_fact', 'message' => $msg];
            }
            $gates['zero_hallucination'] = ['passed' => false, 'details' => implode(' ', $gate2Errors)];
        } else {
            $gates['zero_hallucination'] = ['passed' => true, 'details' => 'All cited metrics & DOM claims match ground truth.'];
        }

        // -----------------------------------------------------------------
        // Gate 3: Proposed Page Format vs Dominant Top-5 SERP Format
        // -----------------------------------------------------------------
        $expectedFormat = trim((string) (
            $serpContext['serpGap']['dominantPageFormat']
            ?? $serpContext['serpGap']['dominant_page_format']
            ?? ''
        ));
        $proposedFormat = trim((string) ($draftOutput['proposedFormat'] ?? ''));

        if ($expectedFormat !== '' && $proposedFormat !== $expectedFormat) {
            $msg = "Proposed page format '{$proposedFormat}' mismatches dominant Top-5 SERP format '{$expectedFormat}'.";
            $failures[] = ['gate' => 'format_alignment', 'code' => 'format_mismatch', 'message' => $msg];
            $gates['format_alignment'] = ['passed' => false, 'details' => $msg];
        } else {
            $gates['format_alignment'] = ['passed' => true, 'details' => "Format '{$proposedFormat}' aligned."];
        }

        // -----------------------------------------------------------------
        // Gate 4: >= 80% Entity Coverage & <= 2.5% Keyword Density Cap
        // -----------------------------------------------------------------
        $combinedCopy = $this->collectDraftText($draftOutput);
        $rawMustCover = $serpContext['serpGap']['mustCoverEntities']
            ?? $serpContext['serpGap']['must_cover_entities']
            ?? [];
        $mustCoverTerms = [];
        foreach ($rawMustCover as $item) {
            $term = is_array($item) ? (string) ($item['term'] ?? '') : (string) $item;
            if (trim($term) !== '') {
                $mustCoverTerms[] = trim($term);
            }
        }

        $covered = [];
        $missing = [];
        $lowerCopy = strtolower($combinedCopy);
        foreach ($mustCoverTerms as $term) {
            if (str_contains($lowerCopy, strtolower($term))) {
                $covered[] = $term;
            } else {
                $missing[] = $term;
            }
        }
        $coverageRatio = $mustCoverTerms !== [] ? (count($covered) / count($mustCoverTerms)) : 1.0;

        $densityTargetText = trim((string) ($draftOutput['bodyCopy'] ?? ''));
        if ($densityTargetText === '') {
            $densityTargetText = $combinedCopy;
        }
        $totalWords = $this->countWords($densityTargetText);
        $densityPct = $this->keywordDensityPercent($densityTargetText, $primaryKw, $totalWords);

        $gate4Errors = [];
        if ($mustCoverTerms !== [] && $coverageRatio < self::MIN_ENTITY_COVERAGE_RATIO) {
            $gate4Errors[] = sprintf(
                'Entity coverage is %.0f%% (%d/%d required >=80%%). Missing: %s.',
                $coverageRatio * 100,
                count($covered),
                count($mustCoverTerms),
                implode(', ', array_slice($missing, 0, 8))
            );
        }
        if ($primaryKw !== '' && $totalWords >= 20 && $densityPct > self::MAX_KEYWORD_DENSITY_PCT) {
            $gate4Errors[] = sprintf(
                "Primary keyword '%s' density is %.2f%% (exceeds %.1f%% stuffing cap).",
                $primaryKw,
                $densityPct,
                self::MAX_KEYWORD_DENSITY_PCT
            );
        }

        if ($gate4Errors !== []) {
            foreach ($gate4Errors as $msg) {
                $failures[] = ['gate' => 'entities_and_density', 'code' => 'entity_or_density_violation', 'message' => $msg];
            }
            $gates['entities_and_density'] = ['passed' => false, 'details' => implode(' ', $gate4Errors)];
        } else {
            $gates['entities_and_density'] = [
                'passed' => true,
                'details' => sprintf('Entity coverage %.0f%%, density %.2f%%.', $coverageRatio * 100, $densityPct),
            ];
        }

        // -----------------------------------------------------------------
        // Gate 5: Valid JSON-LD with https://schema.org @context & @type
        // -----------------------------------------------------------------
        $gate5Errors = $this->validateJsonLd($draftOutput['jsonLd'] ?? null);
        if ($gate5Errors !== []) {
            foreach ($gate5Errors as $msg) {
                $failures[] = ['gate' => 'json_ld_schema', 'code' => 'invalid_json_ld', 'message' => $msg];
            }
            $gates['json_ld_schema'] = ['passed' => false, 'details' => implode(' ', $gate5Errors)];
        } else {
            $gates['json_ld_schema'] = ['passed' => true, 'details' => 'Valid JSON-LD with https://schema.org @context & @type.'];
        }

        $passedGates = 0;
        foreach ($gates as $g) {
            if ($g['passed']) {
                $passedGates++;
            }
        }
        $score = (int) round(($passedGates / 5) * 100);

        return [
            'score' => $score,
            'passed' => $score >= self::MIN_PASS_SCORE && $failures === [],
            'gates' => $gates,
            'failures' => $failures,
            'metrics' => [
                'titlePixelWidth' => $titlePx,
                'metaPixelWidth' => $metaPx,
                'entityCoverageRatio' => round($coverageRatio, 3),
                'keywordDensityPct' => $densityPct,
                'wordCount' => $totalWords,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $serpContext
     * @param array<string, mixed> $draftOutput
     * @return list<string>
     */
    private function auditZeroHallucination(array $serpContext, array $draftOutput): array
    {
        $errors = [];

        $kwMetrics = is_array($serpContext['keywordMetrics'] ?? null) ? $serpContext['keywordMetrics'] : [];
        $targetDom = is_array($serpContext['targetDom'] ?? null) ? $serpContext['targetDom'] : [];
        $psi = is_array($serpContext['psi'] ?? null) ? $serpContext['psi'] : [];

        $expectedMap = [];
        if (array_key_exists('searchVolume', $kwMetrics)) {
            $expectedMap['searchVolume'] = (int) $kwMetrics['searchVolume'];
        }
        if (array_key_exists('kdScore', $kwMetrics)) {
            $expectedMap['kdScore'] = (int) $kwMetrics['kdScore'];
        }
        if (array_key_exists('wordCount', $targetDom)) {
            $expectedMap['wordCount'] = (int) $targetDom['wordCount'];
        }
        if (array_key_exists('statusCode', $targetDom)) {
            $expectedMap['httpStatus'] = (int) $targetDom['statusCode'];
        }
        if (isset($psi['mobile']['crux']['lcpMs'])) {
            $expectedMap['lcpMs'] = (int) $psi['mobile']['crux']['lcpMs'];
        }

        // Byte-for-byte structured citedMetrics verification
        $cited = is_array($draftOutput['citedMetrics'] ?? null) ? $draftOutput['citedMetrics'] : [];
        foreach ($cited as $metricKey => $citedVal) {
            if (!array_key_exists((string) $metricKey, $expectedMap)) {
                $errors[] = "Cited metric '{$metricKey}' is unverified and absent from workspace SERP/DOM telemetry.";
                continue;
            }
            if (!is_numeric($citedVal) || (int) round((float) $citedVal) !== $expectedMap[(string) $metricKey]) {
                $errors[] = sprintf(
                    "Hallucinated %s metric: draft cited '%s', verified context is '%d'.",
                    (string) $metricKey,
                    (string) $citedVal,
                    $expectedMap[(string) $metricKey]
                );
            }
        }

        // Scan inline text for fabricated volume/KD numbers when context metrics are known
        $draftText = $this->collectDraftText($draftOutput);
        if (isset($expectedMap['searchVolume']) && preg_match_all('/\bsearch\s+volume[:\s]+([\d,]+)/i', $draftText, $m) > 0) {
            foreach ($m[1] as $rawNum) {
                $num = (int) str_replace(',', '', $rawNum);
                if ($num !== $expectedMap['searchVolume']) {
                    $errors[] = "Hallucinated search volume {$num} in draft text (verified searchVolume is {$expectedMap['searchVolume']}).";
                }
            }
        }
        if (isset($expectedMap['kdScore']) && preg_match_all('/\b(?:keyword\s+difficulty|kd(?:\s+score)?)[:\s]+(\d{1,3})\b/i', $draftText, $m) > 0) {
            foreach ($m[1] as $rawNum) {
                $num = (int) $rawNum;
                if ($num !== $expectedMap['kdScore']) {
                    $errors[] = "Hallucinated KD score {$num} in draft text (verified kdScore is {$expectedMap['kdScore']}).";
                }
            }
        }

        // Validate DOM claims (including CSR/SPA guard matching Phase 3)
        $rawClaims = is_array($draftOutput['domClaims'] ?? null) ? $draftOutput['domClaims'] : [];
        $claimsLower = array_map(static fn ($c): string => strtolower(trim((string) $c)), $rawClaims);
        $textLower = strtolower($draftText);

        $hasH1 = !empty($targetDom['h1']) || !empty($targetDom['isClientRendered']);
        if ($hasH1 && (in_array('missing_h1', $claimsLower, true) || preg_match('/\b(missing\s+h1|no\s+h1\s+(?:tag|found|present)|lacks\s+(?:an\s+)?h1)\b/', $textLower) === 1)) {
            $errors[] = 'False missing_h1 claim: verified DOM either contains an H1 heading or is a JS-rendered SPA.';
        }

        $hasCanonical = !empty($targetDom['canonicalUrl']) || (($targetDom['canonicalStatus'] ?? '') === 'self');
        if ($hasCanonical && (in_array('missing_canonical', $claimsLower, true) || preg_match('/\b(missing\s+canonical|no\s+canonical\s+(?:tag|link))\b/', $textLower) === 1)) {
            $errors[] = 'False missing_canonical claim: verified DOM already has a canonical URL configured.';
        }

        $hasSchema = !empty($targetDom['schemaTypes']);
        if ($hasSchema && (in_array('missing_schema', $claimsLower, true) || preg_match('/\b(no\s+structured\s+data|missing\s+schema(?:\s+markup)?)\b/', $textLower) === 1)) {
            $errors[] = 'False missing_schema claim: verified DOM already includes JSON-LD schema types.';
        }

        $hasAdequateWords = ((int) ($targetDom['wordCount'] ?? 0) >= DomAnalyzer::THIN_CONTENT_MIN_WORDS) || !empty($targetDom['isClientRendered']);
        if ($hasAdequateWords && (in_array('thin_content', $claimsLower, true) || preg_match('/\b(thin\s+content|0\s+visible\s+words)\b/', $textLower) === 1)) {
            $errors[] = 'False thin_content claim: page exceeds word threshold or is a CSR SPA.';
        }

        // Guard against leaking internal client/project names into public metadata or JSON-LD
        $publicDomain = strtolower(trim((string) ($serpContext['publicDomain'] ?? '')));
        $domainHostLabel = $publicDomain !== '' ? explode('.', preg_replace('#^www\.#i', '', $publicDomain) ?? $publicDomain)[0] : '';
        $internalNames = is_array($serpContext['internalNames'] ?? null) ? $serpContext['internalNames'] : [];
        $publicFields = [
            'title' => (string) ($draftOutput['title'] ?? ''),
            'metaDescription' => (string) ($draftOutput['metaDescription'] ?? ''),
            'jsonLd.description' => is_array($draftOutput['jsonLd'] ?? null) ? (string) ($draftOutput['jsonLd']['description'] ?? '') : '',
        ];
        foreach ($internalNames as $rawName) {
            $name = trim((string) $rawName);
            if (strlen($name) < 3) {
                continue;
            }
            $nameNorm = strtolower(preg_replace('/[^a-z0-9]+/i', '', $name) ?? '');
            if ($nameNorm === '' || $nameNorm === $domainHostLabel || str_contains($publicDomain, $nameNorm)) {
                continue;
            }
            foreach ($publicFields as $fieldLabel => $fieldVal) {
                if ($fieldVal !== '' && stripos($fieldVal, $name) !== false) {
                    $errors[] = "Internal client/project name '{$name}' leaked into public {$fieldLabel}; use the public domain brand instead.";
                }
            }
        }

        // Verify metaDescription and jsonLd.description stay consistent when both are present
        $metaTrim = trim((string) ($draftOutput['metaDescription'] ?? ''));
        $jsonLdDesc = '';
        if (is_array($draftOutput['jsonLd'] ?? null)) {
            $jsonLdDesc = trim((string) ($draftOutput['jsonLd']['description'] ?? ''));
        }
        if ($metaTrim !== '' && $jsonLdDesc !== '' && strcasecmp($metaTrim, $jsonLdDesc) !== 0) {
            $errors[] = 'jsonLd.description must match metaDescription so structured data and snippet copy stay consistent.';
        }

        // Verify any explicit target URL host matches verified serpContext targetUrl host
        $expectedTargetUrl = trim((string) ($serpContext['targetUrl'] ?? ''));
        if ($expectedTargetUrl !== '') {
            $expectedHost = strtolower((string) (parse_url($expectedTargetUrl, PHP_URL_HOST) ?? ''));
            $expectedHost = preg_replace('/^www\./', '', $expectedHost) ?? $expectedHost;
            if ($expectedHost !== '') {
                $urlsToCheck = [];
                if (!empty($draftOutput['targetUrl']) && is_string($draftOutput['targetUrl'])) {
                    $urlsToCheck[] = $draftOutput['targetUrl'];
                }
                if (is_array($draftOutput['jsonLd'] ?? null)) {
                    array_walk_recursive($draftOutput['jsonLd'], static function (mixed $val) use (&$urlsToCheck): void {
                        if (is_string($val) && preg_match('#^https?://#i', trim($val)) === 1) {
                            $urlsToCheck[] = trim($val);
                        }
                    });
                }
                foreach ($urlsToCheck as $candidateUrl) {
                    $candHost = strtolower((string) (parse_url($candidateUrl, PHP_URL_HOST) ?? ''));
                    $candHost = preg_replace('/^www\./', '', $candHost) ?? $candHost;
                    if ($candHost === 'schema.org' || $candHost === '') {
                        continue;
                    }
                    if ($candHost !== $expectedHost) {
                        $errors[] = "URL host '{$candHost}' in draft does not match verified target URL host '{$expectedHost}'.";
                        break;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateJsonLd(mixed $jsonLd): array
    {
        if ($jsonLd === null || $jsonLd === '' || $jsonLd === []) {
            return ['Draft is missing jsonLd structured data block.'];
        }

        $decoded = null;
        if (is_string($jsonLd)) {
            try {
                $decoded = json_decode($jsonLd, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                return ['JSON-LD failed json_decode(): ' . $e->getMessage()];
            }
        } elseif (is_array($jsonLd)) {
            // Re-encode and decode strictly to verify clean JSON serialization round-trip
            $encoded = json_encode($jsonLd);
            if ($encoded === false) {
                return ['JSON-LD array could not be serialized cleanly to JSON.'];
            }
            $decoded = json_decode($encoded, true);
        }

        if (!is_array($decoded)) {
            return ['JSON-LD must decode to a valid JSON object.'];
        }

        $context = (string) ($decoded['@context'] ?? '');
        if (!str_starts_with(strtolower(trim($context)), 'https://schema.org')) {
            return ["JSON-LD @context must be 'https://schema.org' (got '{$context}')."];
        }

        $hasType = !empty($decoded['@type']);
        if (!$hasType && isset($decoded['@graph']) && is_array($decoded['@graph'])) {
            foreach ($decoded['@graph'] as $node) {
                if (is_array($node) && !empty($node['@type'])) {
                    $hasType = true;
                    break;
                }
            }
        }
        if (!$hasType) {
            return ['JSON-LD object must declare at least one Schema.org @type (root or inside @graph).'];
        }

        return [];
    }

    private function containsKeywordStem(string $text, string $primaryKeyword): bool
    {
        $cleanText = strtolower(trim($text));
        $cleanKw = strtolower(trim($primaryKeyword));
        if ($cleanKw === '' || str_contains($cleanText, $cleanKw)) {
            return true;
        }
        $tokens = preg_split('/\s+/u', preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $cleanKw) ?? '', -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens) || $tokens === []) {
            return true;
        }
        $matched = 0;
        foreach ($tokens as $tok) {
            $stem = strlen($tok) >= 5 ? substr($tok, 0, -1) : $tok;
            if (str_contains($cleanText, $stem)) {
                $matched++;
            }
        }
        return ($matched / count($tokens)) >= 0.75;
    }

    /**
     * @param array<string, mixed> $draft
     */
    private function collectDraftText(array $draft): string
    {
        $parts = [
            (string) ($draft['title'] ?? ''),
            (string) ($draft['metaDescription'] ?? ''),
            (string) ($draft['h1'] ?? ''),
            (string) ($draft['bodyCopy'] ?? ''),
            (string) ($draft['draftText'] ?? ''),
        ];
        if (isset($draft['outline']) && is_array($draft['outline'])) {
            foreach ($draft['outline'] as $heading) {
                $parts[] = is_array($heading) ? (string) ($heading['heading'] ?? $heading['title'] ?? '') : (string) $heading;
            }
        }
        if (isset($draft['recommendations']) && is_array($draft['recommendations'])) {
            foreach ($draft['recommendations'] as $rec) {
                $parts[] = is_string($rec) ? $rec : (string) json_encode($rec);
            }
        }
        return trim(implode("\n", array_filter($parts, static fn (string $p): bool => trim($p) !== '')));
    }

    private function keywordDensityPercent(string $text, string $phrase, int $totalWords): float
    {
        $cleanPhrase = trim(strtolower(preg_replace('/\s+/', ' ', $phrase) ?? ''));
        if ($cleanPhrase === '' || $totalWords <= 0) {
            return 0.0;
        }
        $cleanText = strtolower(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '') ?? '');
        $cleanPhraseWords = strtolower(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $cleanPhrase) ?? '') ?? '');
        if ($cleanPhraseWords === '') {
            return 0.0;
        }
        $phraseWordCount = $this->countWords($cleanPhraseWords);
        $occurrences = preg_match_all('/\b' . preg_quote($cleanPhraseWords, '/') . '\b/u', $cleanText);
        if ($occurrences === false || $occurrences === 0) {
            return 0.0;
        }
        return round((($occurrences * $phraseWordCount) / $totalWords) * 100.0, 2);
    }

    private function countWords(string $text): int
    {
        if (trim($text) === '') {
            return 0;
        }
        $count = preg_match_all('/[\p{L}\p{N}]+/u', $text);
        return $count === false ? 0 : $count;
    }
}

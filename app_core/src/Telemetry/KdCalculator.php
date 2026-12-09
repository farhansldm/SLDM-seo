<?php

declare(strict_types=1);

namespace App\Telemetry;

final class KdCalculator
{
    private const STOP_WORDS = [
        'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'for', 'from', 'how', 'in',
        'is', 'it', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'what', 'when',
        'where', 'which', 'who', 'why', 'with',
    ];

    /**
     * Computes Ubersuggest-style deterministic 0–100 Keyword Difficulty from Top-10 live SERP items:
     *   KD = 0.45 * logScaledRefDomains
     *      + 0.25 * normalizedDomainRank
     *      + 0.15 * exactTitleMatchRatio
     *      + 0.15 * homepageDominanceRatio
     *
     * @param list<array<string, mixed>> $serpItems
     * @return array{
     *   kdScore: int,
     *   difficultyBand: string,
     *   breakdown: array{
     *     logScaledRefDomains: float,
     *     normalizedDomainRank: float,
     *     exactTitleMatchRatio: float,
     *     homepageDominanceRatio: float,
     *     analyzedSerpCount: int
     *   }
     * }
     */
    public function calculate(string $keyword, array $serpItems): array
    {
        $top10 = array_slice($serpItems, 0, 10);
        $count = count($top10);
        if ($count === 0) {
            return [
                'kdScore' => 0,
                'difficultyBand' => 'easy',
                'breakdown' => [
                    'logScaledRefDomains' => 0.0,
                    'normalizedDomainRank' => 0.0,
                    'exactTitleMatchRatio' => 0.0,
                    'homepageDominanceRatio' => 0.0,
                    'analyzedSerpCount' => 0,
                ],
            ];
        }

        $cleanKw = $this->normalizeText($keyword);
        $kwTokens = $this->significantTokens($cleanKw);

        $refDomainSum = 0.0;
        $domainRankSum = 0.0;
        $titleMatchSum = 0.0;
        $homepageCount = 0;

        // Reference ceiling: 10,000 referring domains => 100.0 on log10 scale
        $logCeiling = log10(10001.0);

        foreach ($top10 as $item) {
            $refDomains = max(0, (int) ($item['referringDomains'] ?? $item['referring_domains'] ?? 0));
            $refScaled = min(100.0, (log10((float) ($refDomains + 1)) / $logCeiling) * 100.0);
            $refDomainSum += $refScaled;

            $rawRank = (float) ($item['domainRank'] ?? $item['domain_rank'] ?? $item['main_domain_rank'] ?? 0.0);
            // DataForSEO ranks may be 0..1000 (backlinks_info rank) or 0..100 normalized
            $normRank = $rawRank > 100.0 ? ($rawRank / 10.0) : $rawRank;
            $domainRankSum += max(0.0, min(100.0, $normRank));

            $title = $this->normalizeText((string) ($item['title'] ?? ''));
            if ($cleanKw !== '' && $title !== '') {
                if (str_contains($title, $cleanKw)) {
                    $titleMatchSum += 1.0;
                } elseif ($kwTokens !== [] && $this->containsAllTokens($title, $kwTokens)) {
                    $titleMatchSum += 0.6;
                }
            }

            $url = (string) ($item['url'] ?? '');
            if ($this->isHomepageUrl($url)) {
                $homepageCount++;
            }
        }

        $avgLogRefDomains = round($refDomainSum / $count, 2);
        $avgDomainRank = round($domainRankSum / $count, 2);
        $exactTitleRatio = round(min(100.0, ($titleMatchSum / $count) * 100.0), 2);
        $homepageRatio = round(min(100.0, ($homepageCount / $count) * 100.0), 2);

        $rawScore = (0.45 * $avgLogRefDomains)
            + (0.25 * $avgDomainRank)
            + (0.15 * $exactTitleRatio)
            + (0.15 * $homepageRatio);

        $kdScore = (int) max(0, min(100, round($rawScore)));

        return [
            'kdScore' => $kdScore,
            'difficultyBand' => $this->bandForScore($kdScore),
            'breakdown' => [
                'logScaledRefDomains' => $avgLogRefDomains,
                'normalizedDomainRank' => $avgDomainRank,
                'exactTitleMatchRatio' => $exactTitleRatio,
                'homepageDominanceRatio' => $homepageRatio,
                'analyzedSerpCount' => $count,
            ],
        ];
    }

    /**
     * Deterministically classifies search intent from keyword structure and Top-10 SERP URLs/titles.
     *
     * @param list<array<string, mixed>> $serpItems
     * @return array{intent: string, confidence: float, signals: list<string>}
     */
    public function classifyIntent(string $keyword, array $serpItems = []): array
    {
        $kw = strtolower(trim($keyword));
        $scores = [
            'informational' => 0.0,
            'commercial' => 0.0,
            'transactional' => 0.0,
            'navigational' => 0.0,
        ];
        $signals = [];

        if (preg_match('/\b(buy|price|pricing|cost|quote|quotes|book|booking|order|discount|coupon|deal|deals|hire|near me|service|services|agency|shop|store|for sale)\b/', $kw) === 1) {
            $scores['transactional'] += 3.0;
            $signals[] = 'transactional_keyword_modifier';
        }
        if (preg_match('/\b(best|top|vs|versus|compare|comparison|review|reviews|alternative|alternatives|software|tools|platform)\b/', $kw) === 1) {
            $scores['commercial'] += 3.0;
            $signals[] = 'commercial_comparison_modifier';
        }
        if (preg_match('/^(what|how|why|when|where|who|can|does|is)\b|\b(guide|tutorial|examples|definition|meaning|checklist|tips|ideas|learn)\b/', $kw) === 1) {
            $scores['informational'] += 3.0;
            $signals[] = 'informational_query_pattern';
        }
        if (preg_match('/\b(login|sign in|signin|portal|dashboard|official site|contact us|careers|\.com|\.com\.au|\.org)\b/', $kw) === 1) {
            $scores['navigational'] += 3.5;
            $signals[] = 'navigational_brand_cue';
        }

        $top10 = array_slice($serpItems, 0, 10);
        foreach ($top10 as $idx => $item) {
            $url = strtolower((string) ($item['url'] ?? ''));
            $title = strtolower((string) ($item['title'] ?? ''));
            $domain = strtolower((string) ($item['domain'] ?? parse_url($url, PHP_URL_HOST) ?? ''));

            if (preg_match('#/(product|shop|cart|checkout|pricing|book|quote|buy|plans)#', $url) === 1
                || preg_match('/\b(get a quote|book online|shop now|buy now|pricing)\b/', $title) === 1) {
                $scores['transactional'] += 0.6;
            }
            if (preg_match('#/(best|review|reviews|compare|vs|top-\d+)#', $url) === 1
                || preg_match('/\b(best|top \d+|review|vs\.?|compared)\b/', $title) === 1) {
                $scores['commercial'] += 0.6;
            }
            if (str_contains($domain, 'wikipedia.org')
                || preg_match('#/(blog|guide|how-to|learn|docs|wiki|article)#', $url) === 1
                || preg_match('/\b(how to|what is|complete guide|step-by-step)\b/', $title) === 1) {
                $scores['informational'] += 0.6;
            }
            if ($idx === 0 && $this->isHomepageUrl($url) && $domain !== '' && str_contains(str_replace([' ', '-'], '', $kw), explode('.', preg_replace('/^www\./', '', $domain) ?? $domain)[0])) {
                $scores['navigational'] += 2.0;
                $signals[] = 'serp_rank1_exact_brand_homepage';
            }
        }

        arsort($scores);
        $topIntent = (string) array_key_first($scores);
        $topScore = $scores[$topIntent];
        $sum = array_sum($scores);

        if ($topScore <= 0.0) {
            $topIntent = 'informational';
            $confidence = 0.55;
            $signals[] = 'default_informational_fallback';
        } else {
            $confidence = round(min(0.99, max(0.5, $topScore / max(1.0, $sum))), 2);
        }

        return [
            'intent' => $topIntent,
            'confidence' => $confidence,
            'signals' => array_values(array_unique($signals)),
        ];
    }

    private function bandForScore(int $kd): string
    {
        if ($kd <= 29) {
            return 'easy';
        }
        if ($kd <= 54) {
            return 'moderate';
        }
        if ($kd <= 74) {
            return 'hard';
        }
        return 'very_hard';
    }

    private function normalizeText(string $text): string
    {
        $clean = strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '');
        return trim((string) (preg_replace('/\s+/', ' ', $clean) ?? ''));
    }

    /**
     * @return list<string>
     */
    private function significantTokens(string $normalized): array
    {
        if ($normalized === '') {
            return [];
        }
        $parts = explode(' ', $normalized);
        $out = [];
        foreach ($parts as $p) {
            if ($p !== '' && !in_array($p, self::STOP_WORDS, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * @param list<string> $tokens
     */
    private function containsAllTokens(string $normalizedTitle, array $tokens): bool
    {
        $titleWords = array_flip(explode(' ', $normalizedTitle));
        foreach ($tokens as $token) {
            if (!isset($titleWords[$token])) {
                return false;
            }
        }
        return true;
    }

    private function isHomepageUrl(string $url): bool
    {
        $path = parse_url(trim($url), PHP_URL_PATH);
        if ($path === null || $path === false || $path === '' || $path === '/') {
            return true;
        }
        $cleanPath = strtolower(trim((string) $path, '/'));
        return in_array($cleanPath, ['index.html', 'index.php', 'home'], true);
    }
}

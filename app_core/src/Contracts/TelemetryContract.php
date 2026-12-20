<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Core\HttpException;
use App\Core\Uuid;

final class TelemetryContract
{
    /**
     * @param array<string, mixed> $input
     * @return array{keywords: list<string>, locationCode: int, languageCode: string, includeLiveSerp: bool}
     */
    public static function validateKeywordResearch(array $input): array
    {
        $rawList = [];
        if (isset($input['keywords']) && is_array($input['keywords'])) {
            foreach ($input['keywords'] as $kw) {
                if (is_string($kw) && trim($kw) !== '') {
                    $rawList[] = trim($kw);
                }
            }
        } elseif (isset($input['seed']) && is_string($input['seed']) && trim($input['seed']) !== '') {
            $rawList[] = trim($input['seed']);
        } elseif (isset($input['keyword']) && is_string($input['keyword']) && trim($input['keyword']) !== '') {
            $rawList[] = trim($input['keyword']);
        }

        if ($rawList === [] || count($rawList) > 50) {
            throw new HttpException(422, 'validation_error', 'Provide between 1 and 50 keyword strings.', ['field' => 'keywords']);
        }

        return [
            'keywords' => array_values(array_unique($rawList)),
            'locationCode' => self::locationCode($input),
            'languageCode' => self::languageCode($input),
            'includeLiveSerp' => array_key_exists('includeLiveSerp', $input) ? (bool) $input['includeLiveSerp'] : true,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{seed: string, locationCode: int, languageCode: string, limit: int, websiteId: ?string}
     */
    public static function validateKeywordIdeas(array $input): array
    {
        $seed = ValidationHelper::requiredString($input, 'seed', 2, 160);
        $limit = 30;
        if (isset($input['limit'])) {
            if (!is_numeric($input['limit'])) {
                throw new HttpException(422, 'validation_error', "Field 'limit' must be an integer.", ['field' => 'limit']);
            }
            $limit = max(1, min(100, (int) $input['limit']));
        }

        $websiteId = null;
        foreach (['websiteId', 'projectId'] as $key) {
            if (isset($input[$key]) && is_string($input[$key]) && Uuid::isValid($input[$key])) {
                $websiteId = $input[$key];
                break;
            }
        }

        return [
            'seed' => $seed,
            'locationCode' => self::locationCode($input),
            'languageCode' => self::languageCode($input),
            'limit' => $limit,
            'websiteId' => $websiteId,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{keyword: string, locationCode: int, languageCode: string, targetUrl: ?string, competitorUrls: list<string>}
     */
    public static function validateGapAnalysis(array $input): array
    {
        $keyword = ValidationHelper::requiredString($input, 'keyword', 2, 160);
        $targetUrl = ValidationHelper::optionalNullableString($input, 'targetUrl', 1024);

        $compUrls = [];
        if (isset($input['competitorUrls'])) {
            if (!is_array($input['competitorUrls'])) {
                throw new HttpException(422, 'validation_error', "Field 'competitorUrls' must be a list of URLs.", ['field' => 'competitorUrls']);
            }
            foreach (array_slice($input['competitorUrls'], 0, 5) as $u) {
                if (is_string($u) && trim($u) !== '') {
                    $compUrls[] = trim($u);
                }
            }
        }

        return [
            'keyword' => $keyword,
            'locationCode' => self::locationCode($input),
            'languageCode' => self::languageCode($input),
            'targetUrl' => $targetUrl,
            'competitorUrls' => $compUrls,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{url: string, strategies: list<string>}
     */
    public static function validatePsiAnalyze(array $input): array
    {
        $url = ValidationHelper::requiredString($input, 'url', 8, 1024);
        $strategies = ['mobile', 'desktop'];
        if (isset($input['strategies'])) {
            if (!is_array($input['strategies']) || $input['strategies'] === []) {
                throw new HttpException(422, 'validation_error', "Field 'strategies' must be a non-empty list.", ['field' => 'strategies']);
            }
            $parsed = [];
            foreach ($input['strategies'] as $s) {
                $val = strtolower(trim((string) $s));
                if (!in_array($val, ['mobile', 'desktop'], true)) {
                    throw new HttpException(422, 'validation_error', "Invalid PSI strategy '{$val}'. Use mobile or desktop.", ['field' => 'strategies']);
                }
                $parsed[] = $val;
            }
            $strategies = array_values(array_unique($parsed));
        }

        return [
            'url' => $url,
            'strategies' => $strategies,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{projectId: string, startDate: string, endDate: string}
     */
    public static function validateGscSync(string $routeProjectId, array $input): array
    {
        if (!Uuid::isValid($routeProjectId)) {
            throw new HttpException(422, 'validation_error', 'Valid project ID is required.');
        }

        $defaultEnd = gmdate('Y-m-d', time() - 86400);
        $defaultStart = gmdate('Y-m-d', time() - (30 * 86400));

        $startDate = self::dateOrDefault($input['startDate'] ?? null, $defaultStart, 'startDate');
        $endDate = self::dateOrDefault($input['endDate'] ?? null, $defaultEnd, 'endDate');
        if ($startDate > $endDate) {
            throw new HttpException(422, 'validation_error', 'startDate must not be later than endDate.', ['field' => 'startDate']);
        }

        return [
            'projectId' => $routeProjectId,
            'startDate' => $startDate,
            'endDate' => $endDate,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function locationCode(array $input): int
    {
        $val = $input['locationCode'] ?? 2036;
        if (!is_numeric($val) || (int) $val <= 0) {
            throw new HttpException(422, 'validation_error', "Field 'locationCode' must be a positive integer.", ['field' => 'locationCode']);
        }
        return (int) $val;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function languageCode(array $input): string
    {
        $raw = strtolower(trim((string) ($input['languageCode'] ?? 'en')));
        if (strlen($raw) < 2 || strlen($raw) > 10 || preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $raw) !== 1) {
            throw new HttpException(422, 'validation_error', "Field 'languageCode' must be a valid ISO code (e.g. en).", ['field' => 'languageCode']);
        }
        return $raw;
    }

    private static function dateOrDefault(mixed $raw, string $default, string $field): string
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (!is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($raw)) !== 1) {
            throw new HttpException(422, 'validation_error', "Field '{$field}' must be YYYY-MM-DD.", ['field' => $field]);
        }
        return trim($raw);
    }
}

<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Core\HttpException;
use App\Core\Uuid;

final class ProjectContract
{
    public static function normalizeDomain(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '') {
            throw new HttpException(422, 'validation_error', 'Domain is required.', ['field' => 'domain']);
        }
        $candidate = str_contains($clean, '://') ? $clean : 'https://' . $clean;
        $host = parse_url($candidate, PHP_URL_HOST);
        if (!is_string($host) || $host === '' || !str_contains($host, '.') || preg_match('/\s/', $host)) {
            throw new HttpException(422, 'validation_error', 'Enter a valid public domain name (e.g. example.com.au).', ['field' => 'domain']);
        }
        return preg_replace('/^www\./', '', $host) ?? $host;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function validateCreate(array $input): array
    {
        $domain = self::normalizeDomain(ValidationHelper::requiredString($input, 'domain', 3, 255));
        $name = ValidationHelper::optionalNullableString($input, 'name', 150) ?? $domain;
        $clientId = $input['clientId'] ?? null;
        if ($clientId !== null && (!is_string($clientId) || !Uuid::isValid($clientId))) {
            throw new HttpException(422, 'validation_error', 'Invalid client ID.', ['field' => 'clientId']);
        }

        return [
            'clientId' => $clientId,
            'domain' => $domain,
            'name' => $name,
            'industryTag' => ValidationHelper::optionalNullableString($input, 'industryTag', 64) ?? 'general',
            'cms' => ValidationHelper::optionalNullableString($input, 'cms', 64),
            'businessCategory' => ValidationHelper::optionalNullableString($input, 'businessCategory', 120),
            'primaryCountry' => ValidationHelper::optionalNullableString($input, 'primaryCountry', 64) ?? 'Australia',
            'preferredLocale' => ValidationHelper::optionalNullableString($input, 'preferredLocale', 16) ?? 'en-AU',
            'targetLocationCode' => self::positiveInt($input, 'targetLocationCode', 2036),
            'targetLanguageCode' => ValidationHelper::optionalNullableString($input, 'targetLanguageCode', 10) ?? 'en',
            'targetLocations' => self::stringArray($input, 'targetLocations', ['Australia']),
            'targetSearchEngines' => self::stringArray($input, 'targetSearchEngines', ['google']),
            'status' => ValidationHelper::enumValue($input, 'status', ['active', 'paused'], 'active'),
            'gscPropertyUri' => ValidationHelper::optionalNullableString($input, 'gscPropertyUri', 255),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function validateUpdate(array $input): array
    {
        $out = [];
        if (array_key_exists('domain', $input)) {
            $out['domain'] = self::normalizeDomain(ValidationHelper::requiredString($input, 'domain', 3, 255));
        }
        if (array_key_exists('name', $input)) {
            $out['name'] = ValidationHelper::requiredString($input, 'name', 1, 150);
        }
        if (array_key_exists('industryTag', $input)) {
            $out['industryTag'] = ValidationHelper::requiredString($input, 'industryTag', 1, 64);
        }
        if (array_key_exists('cms', $input)) {
            $out['cms'] = ValidationHelper::optionalNullableString($input, 'cms', 64);
        }
        if (array_key_exists('businessCategory', $input)) {
            $out['businessCategory'] = ValidationHelper::optionalNullableString($input, 'businessCategory', 120);
        }
        if (array_key_exists('primaryCountry', $input)) {
            $out['primaryCountry'] = ValidationHelper::requiredString($input, 'primaryCountry', 2, 64);
        }
        if (array_key_exists('preferredLocale', $input)) {
            $out['preferredLocale'] = ValidationHelper::requiredString($input, 'preferredLocale', 2, 16);
        }
        if (array_key_exists('targetLocationCode', $input)) {
            $out['targetLocationCode'] = self::positiveInt($input, 'targetLocationCode', 2036);
        }
        if (array_key_exists('targetLanguageCode', $input)) {
            $out['targetLanguageCode'] = ValidationHelper::requiredString($input, 'targetLanguageCode', 2, 10);
        }
        if (array_key_exists('targetLocations', $input)) {
            $out['targetLocations'] = self::stringArray($input, 'targetLocations', []);
        }
        if (array_key_exists('targetSearchEngines', $input)) {
            $out['targetSearchEngines'] = self::stringArray($input, 'targetSearchEngines', ['google']);
        }
        if (array_key_exists('status', $input)) {
            $out['status'] = ValidationHelper::enumValue($input, 'status', ['active', 'paused']);
        }
        if (array_key_exists('gscPropertyUri', $input)) {
            $out['gscPropertyUri'] = ValidationHelper::optionalNullableString($input, 'gscPropertyUri', 255);
        }
        if ($out === []) {
            throw new HttpException(422, 'validation_error', 'No valid project fields were provided for update.');
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function positiveInt(array $input, string $field, int $default): int
    {
        if (!array_key_exists($field, $input) || $input[$field] === null || $input[$field] === '') {
            return $default;
        }
        if (!is_int($input[$field]) && !ctype_digit((string) $input[$field])) {
            throw new HttpException(422, 'validation_error', "Field '{$field}' must be a positive integer.", ['field' => $field]);
        }
        $num = (int) $input[$field];
        if ($num < 1) {
            throw new HttpException(422, 'validation_error', "Field '{$field}' must be greater than zero.", ['field' => $field]);
        }
        return $num;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $default
     * @return list<string>
     */
    private static function stringArray(array $input, string $field, array $default): array
    {
        if (!array_key_exists($field, $input) || $input[$field] === null) {
            return $default;
        }
        if (!is_array($input[$field])) {
            throw new HttpException(422, 'validation_error', "Field '{$field}' must be an array of strings.", ['field' => $field]);
        }
        $clean = [];
        foreach ($input[$field] as $item) {
            if (!is_string($item)) {
                throw new HttpException(422, 'validation_error', "All values in '{$field}' must be strings.", ['field' => $field]);
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $clean[] = substr($trimmed, 0, 120);
            }
        }
        return array_values(array_unique($clean));
    }
}

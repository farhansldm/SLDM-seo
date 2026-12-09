<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Core\HttpException;
use App\Core\Uuid;

final class AuditContract
{
    /**
     * @param array<string, mixed> $input
     * @return array{projectId: string, maxPages: int}
     */
    public static function validateTrigger(array $input, ?string $routeProjectId = null): array
    {
        $projectId = trim((string) ($routeProjectId ?? $input['projectId'] ?? $input['websiteId'] ?? ''));
        if (!Uuid::isValid($projectId)) {
            throw new HttpException(422, 'validation_error', 'Valid projectId is required.', ['field' => 'projectId']);
        }

        $maxCap = defined('SLDM_CRAWL_DEFAULT_MAX_PAGES') ? (int) SLDM_CRAWL_DEFAULT_MAX_PAGES : 100;
        $maxPages = 25;
        if (array_key_exists('maxPages', $input) && $input['maxPages'] !== null && $input['maxPages'] !== '') {
            if (!is_numeric($input['maxPages'])) {
                throw new HttpException(422, 'validation_error', "Field 'maxPages' must be a positive integer.", ['field' => 'maxPages']);
            }
            $parsed = (int) $input['maxPages'];
            if ($parsed < 1 || $parsed > $maxCap) {
                throw new HttpException(422, 'validation_error', "Field 'maxPages' must be between 1 and {$maxCap}.", ['field' => 'maxPages']);
            }
            $maxPages = $parsed;
        }

        return [
            'projectId' => $projectId,
            'maxPages' => $maxPages,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{pageId: string, issueId: string, resolved: bool}
     */
    public static function validateResolveIssue(array $input): array
    {
        $pageId = trim((string) ($input['pageId'] ?? ''));
        if (!Uuid::isValid($pageId)) {
            throw new HttpException(422, 'validation_error', 'Valid pageId is required.', ['field' => 'pageId']);
        }

        $issueId = ValidationHelper::requiredString($input, 'issueId', 2, 64);
        if (!array_key_exists('resolved', $input) || !is_bool($input['resolved'])) {
            throw new HttpException(422, 'validation_error', "Field 'resolved' must be boolean.", ['field' => 'resolved']);
        }

        return [
            'pageId' => $pageId,
            'issueId' => $issueId,
            'resolved' => $input['resolved'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{format: string}
     */
    public static function validateExport(array $input): array
    {
        return [
            'format' => strtolower(ValidationHelper::enumValue($input, 'format', ['csv', 'html', 'pdf'], 'csv')),
        ];
    }
}

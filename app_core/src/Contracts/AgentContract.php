<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Core\HttpException;
use App\Core\Uuid;

final class AgentContract
{
    public const TASK_TYPES = [
        'content_brief',
        'meta_optimization',
        'schema_generation',
        'keyword_expansion',
        'audit_remediation',
        'ranking_explanation',
    ];

    /**
     * @param array<string, mixed> $input
     * @return array{
     *   projectId: string,
     *   taskType: string,
     *   primaryKeyword: string,
     *   targetUrl: ?string,
     *   industryTag: ?string,
     *   instructions: string,
     *   serpContext: array<string, mixed>
     * }
     */
    public static function validateGenerate(array $input): array
    {
        $projectId = trim((string) ($input['projectId'] ?? $input['websiteId'] ?? ''));
        if (!Uuid::isValid($projectId)) {
            throw new HttpException(422, 'validation_error', 'Valid projectId is required.', ['field' => 'projectId']);
        }

        $taskType = ValidationHelper::enumValue($input, 'taskType', self::TASK_TYPES, 'content_brief');
        $primaryKeyword = ValidationHelper::optionalNullableString($input, 'primaryKeyword', 255) ?? '';
        $targetUrl = ValidationHelper::optionalNullableString($input, 'targetUrl', 1024);
        $industryTag = ValidationHelper::optionalNullableString($input, 'industryTag', 64);
        $instructions = ValidationHelper::optionalNullableString($input, 'instructions', 4000) ?? '';
        $serpContext = isset($input['serpContext']) && is_array($input['serpContext']) ? $input['serpContext'] : [];

        return [
            'projectId' => $projectId,
            'taskType' => $taskType,
            'primaryKeyword' => $primaryKeyword,
            'targetUrl' => $targetUrl,
            'industryTag' => $industryTag,
            'instructions' => $instructions,
            'serpContext' => $serpContext,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{action: string, reasonCode: ?string, reviewerNotes: ?string, correctedOutput: ?array<string, mixed>}
     */
    public static function validateFeedback(array $input): array
    {
        $action = ValidationHelper::enumValue($input, 'action', ['approved', 'edited', 'rejected', 'applied_live']);
        $reasonCode = ValidationHelper::optionalNullableString($input, 'reasonCode', 64);
        $reviewerNotes = ValidationHelper::optionalNullableString($input, 'reviewerNotes', 2000);
        $corrected = null;

        if (array_key_exists('correctedOutput', $input) && $input['correctedOutput'] !== null) {
            if (!is_array($input['correctedOutput'])) {
                throw new HttpException(422, 'validation_error', "Field 'correctedOutput' must be a JSON object.", ['field' => 'correctedOutput']);
            }
            $corrected = $input['correctedOutput'];
        }

        if ($action === 'edited' && ($corrected === null || $corrected === [])) {
            throw new HttpException(422, 'validation_error', 'Edited feedback requires a non-empty correctedOutput payload.', ['field' => 'correctedOutput']);
        }

        return [
            'action' => $action,
            'reasonCode' => $reasonCode,
            'reviewerNotes' => $reviewerNotes,
            'correctedOutput' => $corrected,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{approvalStatus: string}
     */
    public static function validateRuleModeration(array $input): array
    {
        return [
            'approvalStatus' => ValidationHelper::enumValue($input, 'approvalStatus', ['active', 'pending_lead_review', 'archived']),
        ];
    }
}

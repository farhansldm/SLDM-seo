<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Auth\WorkspaceContext;
use App\Core\HttpException;

final class AuthContract
{
    /**
     * @param array<string, mixed> $input
     * @return array{email: string, password: string, workspaceId: ?string}
     */
    public static function validateLogin(array $input): array
    {
        return [
            'email' => ValidationHelper::email($input, 'email'),
            'password' => ValidationHelper::requiredString($input, 'password', 1, 200),
            'workspaceId' => ValidationHelper::optionalNullableString($input, 'workspaceId', 36),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{email: string, fullName: string, password: string, role: string}
     */
    public static function validateInvite(array $input): array
    {
        $password = ValidationHelper::requiredString($input, 'password', 8, 200);
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            throw new HttpException(422, 'validation_error', 'Password must contain letters and numbers.', ['field' => 'password']);
        }

        return [
            'email' => ValidationHelper::email($input, 'email'),
            'fullName' => ValidationHelper::requiredString($input, 'fullName', 2, 120),
            'password' => $password,
            'role' => ValidationHelper::enumValue($input, 'role', WorkspaceContext::VALID_ROLES, 'analyst'),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{role?: string, isActive?: bool}
     */
    public static function validateRoleUpdate(array $input): array
    {
        $out = [];
        if (array_key_exists('role', $input)) {
            $out['role'] = ValidationHelper::enumValue($input, 'role', WorkspaceContext::VALID_ROLES);
        }
        if (array_key_exists('isActive', $input)) {
            if (!is_bool($input['isActive'])) {
                throw new HttpException(422, 'validation_error', "Field 'isActive' must be boolean.", ['field' => 'isActive']);
            }
            $out['isActive'] = $input['isActive'];
        }
        if ($out === []) {
            throw new HttpException(422, 'validation_error', 'Provide role or isActive to update.');
        }
        return $out;
    }
}

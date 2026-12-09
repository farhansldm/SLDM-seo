<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Core\HttpException;

final class ValidationHelper
{
    /**
     * @param array<string, mixed> $input
     */
    public static function requiredString(array $input, string $field, int $min = 1, int $max = 255): string
    {
        $val = $input[$field] ?? null;
        if (!is_string($val)) {
            throw new HttpException(422, 'validation_error', "Field '{$field}' must be a string.", ['field' => $field]);
        }
        $trimmed = trim($val);
        $len = function_exists('mb_strlen') ? mb_strlen($trimmed) : strlen($trimmed);
        if ($len < $min || $len > $max) {
            throw new HttpException(
                422,
                'validation_error',
                "Field '{$field}' must be between {$min} and {$max} characters.",
                ['field' => $field]
            );
        }
        return $trimmed;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function optionalNullableString(array $input, string $field, int $max = 255): ?string
    {
        if (!array_key_exists($field, $input) || $input[$field] === null) {
            return null;
        }
        if (!is_string($input[$field])) {
            throw new HttpException(422, 'validation_error', "Field '{$field}' must be a string or null.", ['field' => $field]);
        }
        $trimmed = trim($input[$field]);
        if ($trimmed === '') {
            return null;
        }
        $len = function_exists('mb_strlen') ? mb_strlen($trimmed) : strlen($trimmed);
        if ($len > $max) {
            throw new HttpException(422, 'validation_error', "Field '{$field}' exceeds {$max} characters.", ['field' => $field]);
        }
        return $trimmed;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function email(array $input, string $field = 'email'): string
    {
        $email = strtolower(self::requiredString($input, $field, 5, 190));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'validation_error', 'Enter a valid email address.', ['field' => $field]);
        }
        return $email;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $allowed
     */
    public static function enumValue(array $input, string $field, array $allowed, ?string $default = null): string
    {
        if (!array_key_exists($field, $input) || $input[$field] === null || $input[$field] === '') {
            if ($default !== null) {
                return $default;
            }
            throw new HttpException(422, 'validation_error', "Field '{$field}' is required.", ['field' => $field]);
        }
        $value = (string) $input[$field];
        if (!in_array($value, $allowed, true)) {
            throw new HttpException(
                422,
                'validation_error',
                "Field '{$field}' must be one of: " . implode(', ', $allowed) . '.',
                ['field' => $field]
            );
        }
        return $value;
    }
}

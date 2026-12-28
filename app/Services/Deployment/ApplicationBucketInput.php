<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Services\Database\S3DestinationInput;
use Closure;

final class ApplicationBucketInput
{
    public const ENDPOINT = 'Use an http:// or https:// address, like https://s3.eu-central-1.amazonaws.com.';

    public const PREFIX = "Use letters, digits and ! _ . * ' ( ) / -, and no two dots in a row.";

    public const PUBLIC = 'Use an https:// address, like https://cdn.example.com.';

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $saved): array
    {
        $keys = $saved ? 'nullable' : 'required';

        return [
            'endpoint' => ['nullable', 'string', 'max:255', 'url:http,https', self::withoutCredentials(...)],
            'region' => ['required', 'string', 'regex:/^[a-z0-9-]{2,32}$/'],
            'bucket' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/'],
            'prefix' => ['nullable', 'string', 'max:200', "regex:/^[A-Za-z0-9!_.*'()\\/-]{0,200}$/", 'not_regex:/\.\./'],
            'access_key_id' => [$keys, 'string', 'max:128'],
            'secret_access_key' => [$keys, 'string', 'max:256'],
            'public_base_url' => ['nullable', 'string', 'max:255', 'url:https', self::withoutCredentials(...)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'endpoint.*' => self::ENDPOINT,
            'region.*' => S3DestinationInput::REGION,
            'bucket.*' => S3DestinationInput::BUCKET,
            'prefix.*' => self::PREFIX,
            'access_key_id.required' => 'Enter the access key ID.',
            'access_key_id.string' => 'Enter the access key ID.',
            'access_key_id.max' => 'An access key ID is at most 128 characters.',
            'secret_access_key.required' => 'Enter the secret access key.',
            'secret_access_key.string' => 'Enter the secret access key.',
            'secret_access_key.max' => 'A secret access key is at most 256 characters.',
            'public_base_url.*' => self::PUBLIC,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function values(array $validated): array
    {
        $optional = fn(string $key, string $trim): ?string => ($value = trim((string) ($validated[$key] ?? ''), $trim)) === '' ? null : $value;

        return array_filter([
            'endpoint' => $optional('endpoint', '/'),
            'region' => $validated['region'],
            'bucket' => $validated['bucket'],
            'prefix' => $optional('prefix', '/'),
            'access_key_id' => ($validated['access_key_id'] ?? '') === '' ? null : $validated['access_key_id'],
            'secret_access_key' => ($validated['secret_access_key'] ?? '') === '' ? null : $validated['secret_access_key'],
            'public_base_url' => $optional('public_base_url', '/'),
        ], fn(mixed $value, string $key): bool => !in_array($key, ['access_key_id', 'secret_access_key'], true) || $value !== null, ARRAY_FILTER_USE_BOTH);
    }

    private static function withoutCredentials(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && (parse_url($value, PHP_URL_USER) !== null || parse_url($value, PHP_URL_PASS) !== null)) {
            $fail($attribute === 'endpoint' ? self::ENDPOINT : self::PUBLIC);
        }
    }
}

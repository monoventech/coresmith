<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\Database\TestCopies\TestCopies;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class TestCopyRequest extends FormRequest
{
    public const MOST_HIDDEN = 200;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'on' => ['nullable', 'string'],
            'from' => ['required', Rule::in(TestCopies::SOURCES)],
            'moment' => ['required_if:from,' . TestCopies::MOMENT, 'nullable', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s'],
            ...self::hiding('present'),
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function hiding(string $presence): array
    {
        return [
            'hides' => [$presence, 'array', 'max:' . self::MOST_HIDDEN],
            'hides.*.schema' => ['nullable', 'string', 'max:63'],
            'hides.*.table' => ['required', 'string', 'max:64'],
            'hides.*.column' => ['required', 'string', 'max:64'],
            'hides.*.as' => ['required', Rule::in(HiddenColumn::KINDS)],
        ];
    }

    public static function at(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::createFromFormat(strlen($value) === 16 ? '!Y-m-d\TH:i' : '!Y-m-d\TH:i:s', $value, 'UTC') ?: null : null;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.*' => 'Pick where the copy comes from.',
            'moment.*' => 'Pick a day and a time.',
            'hides.max' => 'Hide ' . self::MOST_HIDDEN . ' columns at most.',
            'hides.*' => 'Pick the columns to hide again.', 'hides.*.*' => 'Pick the columns to hide again.',
        ];
    }

    /**
     * @return list<HiddenColumn>
     */
    public function hides(): array
    {
        return array_values(array_map(HiddenColumn::from(...), (array) $this->validated('hides', [])));
    }

    public function moment(): ?CarbonImmutable
    {
        return self::at($this->validated('moment'));
    }
}

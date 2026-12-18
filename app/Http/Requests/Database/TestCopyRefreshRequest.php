<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\Database\TestCopies\TestCopies;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class TestCopyRefreshRequest extends FormRequest
{
    use ReplacesData {
        messages as replacingMessages;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'from' => ['required', Rule::in([TestCopies::NEWEST, TestCopies::NOW])],
            'hides' => ['sometimes', 'array', 'max:' . TestCopyRequest::MOST_HIDDEN],
            'hides.*.schema' => ['nullable', 'string', 'max:63'],
            'hides.*.table' => ['required', 'string', 'max:64'],
            'hides.*.column' => ['required', 'string', 'max:64'],
            'hides.*.as' => ['required', Rule::in(HiddenColumn::KINDS)],
            ...$this->replacing(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [...$this->replacingMessages(), 'from.*' => 'Pick where the copy comes from.', 'hides.*' => 'Pick the columns to hide again.'];
    }

    /**
     * @return list<HiddenColumn>|null
     */
    public function hides(): ?array
    {
        return $this->has('hides') ? array_values(array_map(HiddenColumn::from(...), (array) $this->validated('hides', []))) : null;
    }

    /**
     * @return list<string>
     */
    public function stops(): array
    {
        return array_values(array_map(strval(...), (array) $this->validated('stop', [])));
    }
}

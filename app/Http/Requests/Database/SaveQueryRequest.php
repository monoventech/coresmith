<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Models\SavedQuery;
use Illuminate\Foundation\Http\FormRequest;

final class SaveQueryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => [$this->route('savedQuery') === null ? 'required' : 'prohibited', 'string', 'max:' . SavedQuery::LONGEST_NAME],
            'sql' => ['required', 'string', 'max:' . SavedQuery::LONGEST],
            'before' => [$this->route('savedQuery') === null ? 'prohibited' : 'required', 'string', 'max:' . SavedQuery::LONGEST],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Give it a name.',
            'name.max' => 'Pick a name of up to ' . SavedQuery::LONGEST_NAME . ' characters.',
            'sql.required' => 'Write some SQL first.',
            'sql.max' => 'That is too long to save. Coresmith keeps queries of up to ' . number_format(SavedQuery::LONGEST) . ' characters.',
        ];
    }

    public function sql(string $field = 'sql'): string
    {
        return str_replace(["\0", "\r\n"], ['', "\n"], $this->string($field)->trim()->value());
    }
}

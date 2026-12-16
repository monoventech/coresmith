<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use Illuminate\Foundation\Http\FormRequest;

final class RunSqlRequest extends FormRequest
{
    public const LONGEST = 100_000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sql' => ['required', 'string', 'max:' . self::LONGEST],
            'changes' => ['nullable', 'boolean'],
            'sure' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sql.required' => 'Write some SQL first.',
            'sql.max' => 'That is too long to run here. Connect with your own client instead.',
        ];
    }

    public function sql(): string
    {
        return str_replace(["\0", "\r\n"], ['', "\n"], $this->string('sql')->value());
    }
}

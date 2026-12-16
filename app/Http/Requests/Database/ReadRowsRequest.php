<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Enums\RowTest;
use App\Services\Database\RowsAsked;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ReadRowsRequest extends FormRequest
{
    public const MOST_PAGES = 10_000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'schema' => ['nullable', 'string', 'max:63'],
            'table' => ['required', 'string', 'max:64'],
            'page' => ['nullable', 'integer', 'min:1', 'max:' . self::MOST_PAGES],
            'sort' => ['nullable', 'string', 'max:64'],
            'descending' => ['nullable', 'boolean'],
            'column' => ['nullable', 'string', 'max:64'],
            'test' => ['nullable', 'required_with:column', Rule::enum(RowTest::class)],
            'value' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function asked(): RowsAsked
    {
        return new RowsAsked(
            page: $this->integer('page', 1),
            sort: $this->string('sort')->value() ?: null,
            descending: $this->boolean('descending'),
            column: $this->string('column')->value() ?: null,
            test: $this->enum('test', RowTest::class),
            value: str_replace("\0", '', $this->string('value')->value()),
        );
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Enums\DatabaseType;
use App\Services\Database\DataTable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class ChangeRowRequest extends FormRequest
{
    public const LONGEST = 1_000_000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'schema' => ['nullable', 'string', 'max:63'],
            'table' => ['required', 'string', 'max:64'],
            'key' => ['nullable', 'json', 'max:20000'],
            'before' => ['nullable', 'json', 'max:' . self::LONGEST],
            'set' => ['required', 'json', 'max:' . self::LONGEST],
            'once' => ['nullable', 'string', 'regex:/\A[\w-]{8,64}\z/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['set.max' => 'That is too long to save here. Use the SQL tab instead.'];
    }

    /**
     * @return list<string>
     */
    public function key(): array
    {
        return array_values(array_filter((array) json_decode((string) $this->input('key'), true), is_string(...)));
    }

    public function once(): ?string
    {
        return $this->string('once')->value() === '' ? null : hash('xxh128', (string) json_encode($this->validated()));
    }

    /**
     * @return array<string, string|null>
     */
    public function before(): array
    {
        return $this->values('before');
    }

    /**
     * @return array<string, string|null>
     */
    public function set(DatabaseType $type, DataTable $table): array
    {
        $set = $this->values('set');

        foreach (array_keys($set) as $name) {
            if ($table->column((string) $name)?->writable($type) !== true) {
                throw ValidationException::withMessages(['set' => "{$name} can't be changed here. Use the SQL tab instead."]);
            }
        }

        return $set;
    }

    /**
     * @return array<string, string|null>
     */
    private function values(string $from): array
    {
        $values = json_decode((string) $this->input($from), true);

        return array_map(fn(?string $value): ?string => $value === null ? null : str_replace("\0", '', $value), array_filter(is_array($values) ? $values : [], fn(mixed $value): bool => $value === null || is_string($value)));
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Services\Database\DataSource;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

final class ImportDatabaseRequest extends FormRequest
{
    use ReplacesData;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['data_from' => ['required', 'string', 'max:4096', $this->readable(...)], ...$this->replacing()];
    }

    public function source(): DataSource
    {
        return DataSource::read($this->database()->type, (string) $this->validated('data_from'));
    }

    private function readable(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            if (DataSource::read($this->database()->type, (string) $value)->is($this->database())) {
                $fail("That's {$this->database()->name} itself. Enter the address of the database to copy from.");
            }
        } catch (InvalidArgumentException $e) {
            $fail($e->getMessage());
        }
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Enums\DatabaseAccess;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\CoresmithDatabase;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StoreDatabaseUserRequest extends FormRequest
{
    public const PATTERN = '/^[a-z][a-z0-9_]{1,31}$/D';

    public function authorize(): bool
    {
        $database = $this->route('database');

        return $database instanceof ManagedDatabase && $this->user()->can('configure', $database) && $this->user()->can('viewCredentials', $database);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'regex:' . self::PATTERN, 'not_regex:/^pg_/', Rule::notIn(DatabaseUser::RESERVED)],
            'access' => ['required', Rule::enum(DatabaseAccess::class)],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $server = $this->route('server');
            $database = $this->route('database');

            if ($validator->errors()->isNotEmpty() || !$server instanceof Server || !$database instanceof ManagedDatabase) {
                return;
            }

            $name = $this->string('name')->value();

            if ($database->extraUsers()->count() >= DatabaseUser::MOST) {
                $validator->errors()->add('name', "{$database->name} already has " . DatabaseUser::MOST . ' users of its own. Remove one first.');
            } elseif (DatabaseUser::takenOn($server, $name) || app(CoresmithDatabase::class)->claims($server, $database->type, $name)) {
                $validator->errors()->add('name', "{$server->name} already has a database user called {$name}. Pick another name.");
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $shape = 'Start with a letter, then use lower-case letters, numbers and underscores, up to 32 in all.';

        return [
            'name.required' => 'Give the user a name.',
            'name.regex' => $shape,
            'name.not_regex' => 'PostgreSQL keeps names that start with pg_ for itself. Pick another name.',
            'name.not_in' => 'The database keeps that name for itself. Pick another name.',
            'access.*' => 'Pick what this user may do.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => is_string($this->input('name')) ? strtolower(trim($this->input('name'))) : $this->input('name')]);
    }
}

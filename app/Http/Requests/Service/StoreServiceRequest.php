<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Service;

use App\Enums\ServiceKind;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StoreServiceRequest extends ServiceRequest
{
    public function authorize(): bool
    {
        $server = $this->route('server');

        return $server instanceof Server && $this->user()->can('create', [Service::class, $server]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'kind' => ['required', Rule::enum(ServiceKind::class)],
            'token' => ['nullable', 'string', 'max:500', 'regex:/^[\x21-\x7E]+$/D'],
            ...$this->settings($this->machine(), $this->kind()->isAgent()),
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (!$validator->errors()->has('name') && Str::slug($this->string('name')->value()) === '') {
                $validator->errors()->add('name', 'Use at least one letter or number in the name.');
            }
        }];
    }

    public function kind(): ServiceKind
    {
        return ServiceKind::tryFrom($this->string('kind')->value()) ?? ServiceKind::Command;
    }

    public function machine(): Server
    {
        $server = $this->route('server');

        return $server instanceof Server ? $server : abort(404);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [...parent::messages(), 'token.regex' => "That doesn't look like an access token. Copy it again without spaces or line breaks."];
    }
}

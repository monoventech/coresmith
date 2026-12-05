<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\Ability;
use App\Enums\AiProviderType;
use App\Services\Teams\TeamContext;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreAiProviderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $team = app(TeamContext::class)->team();

        return $team !== null && $this->user()->hasTeamAbility($team, Ability::ManageAi);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $type = AiProviderType::tryFrom((string) $this->input('type'));

        return [
            'type' => ['required', Rule::enum(AiProviderType::class)],
            'api_key' => [$type?->key() === 'optional' ? 'nullable' : 'required', 'string', 'max:500', 'regex:/^\S+$/'],
            'base_url' => [$type?->needsAddress() === true ? 'required' : 'prohibited', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'api_key.required' => 'Paste the API key from your provider.',
            'api_key.regex' => 'An API key has no spaces. Copy it again.',
            'base_url.required' => 'Enter the address of your model server.',
        ];
    }
}

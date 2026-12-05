<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\Ability;
use App\Services\Teams\TeamContext;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateAiSettingsRequest extends FormRequest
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
        return [
            'enabled' => ['sometimes', 'boolean'],
            'main_provider_id' => ['sometimes', 'required', 'string', 'size:26'],
            'main_model' => ['required_with:main_provider_id', 'string', 'max:200', 'regex:/^\S+$/'],
            'small_provider_id' => ['nullable', 'string', 'size:26'],
            'small_model' => ['nullable', 'required_with:small_provider_id', 'string', 'max:200', 'regex:/^\S+$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'main_model.required_with' => 'Pick a main model.',
            'main_model.regex' => 'A model name has no spaces. Copy it from your provider.',
            'small_model.regex' => 'A model name has no spaces. Copy it from your provider.',
        ];
    }
}

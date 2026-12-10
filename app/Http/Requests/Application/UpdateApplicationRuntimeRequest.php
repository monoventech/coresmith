<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Application;

use App\Models\Application;
use App\Services\Runtime\Catalog;
use App\Services\Runtime\RuntimeLifecycle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateApplicationRuntimeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $application = $this->route('application');

        return $application instanceof Application && $this->user()?->can('update', $application) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $runtime = $this->runtime();

        return [
            'runtime' => ['nullable', 'string', Rule::in($this->runtimes())],
            'runtime_version' => ['nullable', 'string', Rule::in($runtime === null ? [] : [...app(Catalog::class)->choices($runtime), ...$this->current($runtime)])],
            'acknowledge_eol' => ['boolean'],
        ];
    }

    public function runtime(): ?string
    {
        $asked = $this->input('runtime');
        $runtimes = $this->runtimes();

        if (is_string($asked) && $asked !== '') {
            return in_array($asked, $runtimes, true) ? $asked : null;
        }

        return $runtimes[0] ?? null;
    }

    public function pin(): ?string
    {
        $pin = $this->input('runtime_version');

        return is_string($pin) && $pin !== '' ? $pin : null;
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $runtime = $this->runtime();
                $pin = $this->pin();

                if ($runtime === null || $pin === null || $this->boolean('acknowledge_eol') || $validator->errors()->has('runtime_version')) {
                    return;
                }

                if (app(RuntimeLifecycle::class)->status($runtime, $pin)->isEol()) {
                    $validator->errors()->add('runtime_version', app(Catalog::class)->label($runtime) . " {$pin} no longer gets security fixes. Confirm you want it, or pick another version.");
                }
            },
        ];
    }

    /**
     * @return list<string>
     */
    private function runtimes(): array
    {
        $application = $this->route('application');

        return $application instanceof Application ? $application->runtimeNames() : [];
    }

    /**
     * @return list<string>
     */
    private function current(string $runtime): array
    {
        $application = $this->route('application');
        $pin = $application instanceof Application ? $application->pin($runtime) : null;

        return $pin === null ? [] : [$pin];
    }
}

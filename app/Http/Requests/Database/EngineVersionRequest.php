<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\EngineUpgraders;
use App\Services\Teams\TeamAccess;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class EngineVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $database = $this->route('database');
        $server = $this->route('server');

        abort_unless($database instanceof ManagedDatabase && $server instanceof Server && $database->server_id === $server->getKey(), 404);
        Gate::authorize('view', $database);
        Gate::authorize('update', $server);
        abort_unless($database->versioned(), 404);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $server = $this->route('server');
        $back = $this->routeIs('servers.databases.engine.version.back');
        $engine = DatabaseEngine::of($server, $this->route('database')->type);

        return [
            ...($back ? ['name' => ['required', 'string', Rule::in([$server->name])]] : ['to' => ['required', 'integer', Rule::in(EngineUpgraders::newer($engine->type, $server, $engine->version))]]),
            'stop' => ['array'],
            'stop.*' => ['string', $this->near(...), $this->seen(...)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $server = $this->route('server')->name;

        return [
            'to.*' => 'Pick one of the newer versions.',
            'name.*' => "Type {$server} to confirm.",
        ];
    }

    /**
     * @return list<string>
     */
    public function stops(): array
    {
        return array_values(array_map(strval(...), (array) $this->validated('stop', [])));
    }

    private function near(string $attribute, mixed $value, Closure $fail): void
    {
        $server = $this->route('server');

        if (!is_string($value) || !Application::query()->near((string) $server->getKey())->whereKey($value)->exists()) {
            $fail("Only apps on {$server->name}, or connected to a database there, can be stopped.");
        }
    }

    private function seen(string $attribute, mixed $value, Closure $fail): void
    {
        $application = is_string($value) ? Application::query()->find($value) : null;

        if ($application instanceof Application && !app(TeamAccess::class)->canSeeApplication($this->user(), $application)) {
            $fail("One of those apps isn't one you can see. Reload the page and choose again.");
        }
    }
}

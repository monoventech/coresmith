<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Enums\DatabaseType;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\EngineSettings;
use App\Services\Database\Pool\DatabasePools;
use App\Services\Server\ServerMemory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class EngineSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('view', $this->database());
        Gate::authorize('update', $this->machine());

        abort_unless($this->database()->tunable(), 404);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $step = $this->database()->type === DatabaseType::Mysql ? ['multiple_of:' . EngineSettings::MYSQL_STEP_MB] : [];

        return [
            'memory_mb' => ['bail', 'required', 'integer', 'min:' . EngineSettings::SMALLEST_MB, 'max:' . $this->largest(), ...$step],
            'max_connections' => ['bail', 'required', 'integer', 'min:' . $this->fewest(), 'max:' . $this->most()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $memory = 'Enter between ' . EngineSettings::SMALLEST_MB . " and {$this->largest()} MB.";
        $connections = "Enter between {$this->fewest()} and {$this->most()} connections." . ($this->fewest() > EngineSettings::FEWEST ? ' Connection pooling needs that many.' : '');

        return [
            'memory_mb.required' => $memory,
            'memory_mb.integer' => $memory,
            'memory_mb.min' => $memory,
            'memory_mb.max' => $memory,
            'memory_mb.multiple_of' => DatabaseEngine::nameOn($this->machine(), DatabaseType::Mysql) . ' takes memory in steps of ' . EngineSettings::MYSQL_STEP_MB . ' MB, such as 256 or 384.',
            'max_connections.required' => $connections,
            'max_connections.integer' => $connections,
            'max_connections.min' => $connections,
            'max_connections.max' => $connections,
        ];
    }

    public function settings(): EngineSettings
    {
        return new EngineSettings((int) $this->validated('memory_mb'), (int) $this->validated('max_connections'));
    }

    private function largest(): int
    {
        return EngineSettings::largest(ServerMemory::mb($this->machine()));
    }

    private function fewest(): int
    {
        return DatabasePools::fewestConnections($this->machine(), $this->database()->type);
    }

    private function most(): int
    {
        return EngineSettings::most(ServerMemory::mb($this->machine()));
    }

    private function machine(): Server
    {
        $server = $this->route('server');

        abort_unless($server instanceof Server, 404);

        return $server;
    }

    private function database(): ManagedDatabase
    {
        $database = $this->route('database');

        abort_unless($database instanceof ManagedDatabase && $database->server_id === $this->machine()->id, 404);

        return $database;
    }
}

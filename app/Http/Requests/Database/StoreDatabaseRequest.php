<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Database;

use App\Enums\Ability;
use App\Enums\DatabaseType;
use App\Enums\PrivilegeLevel;
use App\Models\Application;
use App\Models\DatabaseReplica;
use App\Models\Server;
use App\Services\Database\AppDatabaseChoice;
use App\Services\Database\PostgresVersions;
use App\Services\Links\ServerLinks;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StoreDatabaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $server = $this->route('server');

        return $server instanceof Server
            && $this->user()->can('view', $server)
            && $this->user()->hasTeamAbility($server->team, Ability::CreateDatabase);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(DatabaseType::class)->only(DatabaseType::servers())],
            'application_id' => ['required', 'string'],
            'privilege_level' => ['required_unless:type,redis', 'nullable', Rule::enum(PrivilegeLevel::class)],
            'version' => ['nullable', 'integer', Rule::in($this->route('server') instanceof Server ? PostgresVersions::toStartOn($this->route('server')) : [])],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $application = $this->application();

            if ($application === null || !$this->user()->can('manageEnvironment', $application)) {
                $validator->errors()->add('application_id', 'Pick an app you can change.');

                return;
            }

            $held = DatabaseReplica::refusesNew($this->route('server'), $this->type());

            if ($held !== null) {
                $validator->errors()->add('type', $held);

                return;
            }

            $refused = $application->server === null ? null : app(ServerLinks::class)->refusal($this->user(), $this->route('server'), $application->server);

            if ($refused !== null) {
                $validator->errors()->add('application_id', $refused);

                return;
            }

            $uses = AppDatabaseChoice::uses($this->user(), $application)[$this->type() === DatabaseType::Redis ? 'redis' : 'sql'];

            if ($uses !== null) {
                $validator->errors()->add('application_id', "{$application->name} already uses {$uses}.");
            }
        }];
    }

    public function application(): ?Application
    {
        $server = $this->route('server');

        return $server instanceof Server ? Application::query()->where('team_id', $server->team_id)->whereKey($this->string('application_id')->value())->first() : null;
    }

    public function type(): DatabaseType
    {
        return DatabaseType::from($this->string('type')->value());
    }

    public function version(): ?int
    {
        return $this->type() === DatabaseType::Postgresql && $this->filled('version') ? $this->integer('version') : null;
    }

    public function privileges(): PrivilegeLevel
    {
        return PrivilegeLevel::tryFrom($this->string('privilege_level')->value()) ?? PrivilegeLevel::Standard;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'application_id.required' => 'Pick the app this database is for.',
            'version.*' => 'Pick one of the versions listed.',
        ];
    }
}

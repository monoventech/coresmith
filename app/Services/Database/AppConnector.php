<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Links\ServerLinks;
use App\Services\Teams\TeamAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class AppConnector
{
    public const SHOWN = 8;

    public const RESTART = 'restart';

    public const START = 'start';

    public const DEPLOY = 'deploy';

    public const AWAY = 'away';

    public const LATER = 'later';

    private const HERE = ['', '127.0.0.1', 'localhost', '::1'];

    public function __construct(private TeamAccess $access, private AppDatabaseState $state, private DatabaseConnections $connections, private AppSettings $settings, private EnvironmentFile $environment, private ServerLinks $links) {}

    /**
     * @return array{apps: list<array{id: string, name: string, server: string|null, uses: array{kind: string, name: string|null}|null, when: string, reason: string|null}>, total: int}
     */
    public function search(User $user, ManagedDatabase $database, string $search): array
    {
        $found = $this->access->applications($user, $database->team)
            ->with('server')
            ->whereHas('server', fn(Builder $servers) => $servers->where('status', ServerStatus::Active))
            ->whereDoesntHave('databases', fn(Builder $databases) => $databases->whereKey($database->getKey()))
            ->orderBy('applications.name')
            ->get()
            ->filter(fn(Application $application): bool => ($search === '' || mb_stripos((string) $application->name, $search) !== false) && $this->connectable($user, $application))
            ->sortBy(fn(Application $application): int => $application->server_id === $database->server_id ? 0 : 1)
            ->values();

        return [
            'apps' => $found->take(self::SHOWN)->map(fn(Application $application): array => [
                'id' => (string) $application->getKey(),
                'name' => (string) $application->name,
                'server' => $application->server_id === $database->server_id ? null : (string) $application->server?->name,
                'uses' => $this->uses($user, $application, $database->type === DatabaseType::Redis),
                'when' => $this->when($user, $application),
                'reason' => $this->refusal($user, $application, $database),
            ])->all(),
            'total' => $found->count(),
        ];
    }

    public function connectable(User $user, Application $application): bool
    {
        return $application->type !== ApplicationType::Static && $user->can('manageEnvironment', $application);
    }

    public function refusal(User $user, Application $application, ManagedDatabase $database): ?string
    {
        return match (true) {
            $application->server === null => 'Pick an app from the list.',
            $database->status !== ManagedDatabase::READY => "{$database->name} isn't ready yet.",
            $database->server?->status !== ServerStatus::Active => "{$database->server?->name} isn't ready yet, so nothing can connect to {$database->name} now.",
            ($engine = DatabaseEngine::changingOn($database->server, $database->type)) !== null => "{$engine->name()} on {$database->server->name} is being changed. Connect {$application->name} once it's done.",
            $database->restoring() => "Wait for the restore of {$database->name} to finish, then connect {$application->name}.",
            $database->server?->unreachable_since !== null => "{$database->server->name} isn't answering, so nothing can connect to {$database->name} now.",
            ApplicationMove::query()->where('application_id', $application->getKey())->whereIn('state', ApplicationMove::BEFORE_CUT_OVER)->exists() => "{$application->name} is moving to another server. Connect it once it's there.",
            DatabaseHandOver::switching($application) => "{$application->name} is switching databases. Try again in a minute.",
            $application->server_id !== $database->server_id && $database->onSharedRedis() => "{$database->name} has no password, so only apps on {$database->server?->name} can use it.",
            default => $this->links->refusal($user, $database->server, $application->server),
        };
    }

    public function connect(User $user, Application $application, ManagedDatabase $database, bool $restart): string
    {
        $redis = $database->type === DatabaseType::Redis;
        $horizon = $redis && $this->state->horizon($application);
        $others = $this->others($application, $redis)->reject(fn(ManagedDatabase $other): bool => $other->is($database));

        $others->each(fn(ManagedDatabase $other) => $this->connections->leave($application, $other));
        $this->connections->connect($application, $database);
        !$horizon || $this->settings->give($application, ['QUEUE_CONNECTION' => 'redis']);

        $when = $this->when($user, $application);
        $names = [...array_keys($this->connections->variables($application, $database)), ...($horizon ? ['QUEUE_CONNECTION'] : [])];

        if ($when === self::START || ($when === self::RESTART && $restart)) {
            $this->settings->renew($application, $names);
        }

        return implode(' ', array_filter([
            "Connected {$application->name} to {$database->name}.",
            match (true) {
                $when === self::DEPLOY => "{$application->name} uses it from its next deploy.",
                $when === self::AWAY => "{$application->server->name} isn't answering, so {$application->name} keeps its older settings for now.",
                $when === self::START => "{$application->name} uses it when it starts.",
                $when === self::RESTART && $restart => "Restarting {$application->name} now.",
                default => "{$application->name} keeps its older settings until it restarts or deploys.",
            },
            ...$others->map(fn(ManagedDatabase $other): string => ($this->access->canSeeDatabase($user, $other) ? $other->name : 'The database it used') . ' keeps its data.'),
        ]));
    }

    private function when(User $user, Application $application): string
    {
        return match (true) {
            !$this->settings->runs($application) => self::DEPLOY,
            AppSettings::away($application) => self::AWAY,
            AppSettings::idle($application) => self::START,
            !$user->can('update', $application) => self::LATER,
            default => self::RESTART,
        };
    }

    /**
     * @return array{kind: string, name: string|null}|null
     */
    private function uses(User $user, Application $application, bool $redis): ?array
    {
        $connected = $this->others($application, $redis)->first();
        $host = $connected === null ? $this->host($application, $redis) : null;

        return match (true) {
            $connected !== null => $this->access->canSeeDatabase($user, $connected) ? ['kind' => 'database', 'name' => (string) $connected->name] : ['kind' => 'hidden', 'name' => null],
            !$redis && $this->state->database($application) === 'sqlite' => ['kind' => 'sqlite', 'name' => null],
            $host !== null => ['kind' => 'elsewhere', 'name' => $host],
            default => null,
        };
    }

    private function host(Application $application, bool $redis): ?string
    {
        $variables = $this->environment->parse((string) $application->env_variables);

        foreach ($redis ? ['REDIS_URL', 'REDIS_HOST'] : ['DB_URL', 'DATABASE_URL', 'SPRING_DATASOURCE_URL', 'DB_HOST'] as $name) {
            $value = trim($variables[$name] ?? '');
            $host = str_ends_with($name, '_HOST') ? $value : (string) parse_url(Str::after($value, 'jdbc:'), PHP_URL_HOST);

            if (!in_array(trim($host, '[]'), self::HERE, true)) {
                return $host;
            }
        }

        return null;
    }

    /**
     * @return Collection<int, ManagedDatabase>
     */
    private function others(Application $application, bool $redis): Collection
    {
        return $application->databases()->whereIn('type', $redis ? [DatabaseType::Redis] : [DatabaseType::Postgresql, DatabaseType::Mysql])->orderBy('name')->get();
    }
}

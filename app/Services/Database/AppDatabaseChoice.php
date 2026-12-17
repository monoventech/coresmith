<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\Ability;
use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\PrivilegeLevel;
use App\Enums\ServerStatus;
use App\Models\Application;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Deployment\ReleasePaths;
use App\Services\Deployment\StackDefaults;
use App\Services\Links\ServerLinks;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Teams\TeamAccess;
use Illuminate\Database\Eloquent\Builder;

final readonly class AppDatabaseChoice
{
    public const DATABASE = '/^(sqlite|none|new:(postgresql|mysql)|existing:[0-9A-Za-z]{26})$/D';

    public const SQLITE_FRAMEWORKS = ['laravel', 'rails', 'django'];

    public const REDIS = '/^(none|new|existing:[0-9A-Za-z]{26})$/D';

    private const SQL = [DatabaseType::Postgresql, DatabaseType::Mysql];

    public function __construct(private DatabaseCreator $creator, private DatabaseConnections $connections, private StackDefaults $defaults, private ServerLinks $links) {}

    public static function horizon(?RepositoryFacts $facts): bool
    {
        return $facts !== null && array_key_exists('laravel/horizon', (array) ($facts->json('composer.json')['require'] ?? []));
    }

    /**
     * @return list<array{value: string, name: string, type: string, server: string|null}>
     */
    public function offered(Server $server, User $user): array
    {
        $partners = $this->links->partners($user, $server, false);

        return $this->reachable($server)->whereIn('server_id', $partners->keys())->orderBy('name')->get()
            ->filter(fn(ManagedDatabase $database): bool => $user->can('viewCredentials', $database))
            ->map(fn(ManagedDatabase $database): array => [
                'value' => 'existing:' . $database->getKey(),
                'name' => (string) $database->name,
                'type' => (string) $database->type?->value,
                'server' => $database->server_id === $server->getKey() ? null : (string) $partners[$database->server_id]->name,
            ])
            ->sortBy(fn(array $choice): int => $choice['server'] === null ? 0 : 1)
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function problems(Server $server, User $user, ?string $database, ?string $redis): array
    {
        $problems = [];

        foreach (['database' => [(string) $database, self::SQL], 'redis' => [(string) $redis, [DatabaseType::Redis]]] as $field => [$choice, $types]) {
            if (str_starts_with($choice, 'new') && ($server->status !== ServerStatus::Active || !$user->hasTeamAbility($server->team, Ability::CreateDatabase))) {
                $problems[$field] = $server->status === ServerStatus::Active
                    ? "Your role can't create databases. Pick one that's already on {$server->name}."
                    : "Coresmith can create a database once {$server->name} is ready. Pick another option for now.";
            } elseif (str_starts_with($choice, 'new:') && ($held = DatabaseReplica::refusesNew($server, DatabaseType::from(substr($choice, 4)))) !== null) {
                $problems[$field] = $held;
            }

            if (str_starts_with($choice, 'existing:')) {
                $existing = $this->existing($server, substr($choice, 9), $types);
                $refused = $existing === null || !$user->can('viewCredentials', $existing) ? 'Pick one of the databases in the list.' : $this->links->refusal($user, $existing->server, $server);

                if ($refused !== null) {
                    $problems[$field] = $refused;
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<ManagedDatabase>
     */
    public function apply(Application $application, ?string $database, ?string $redis, bool $horizon = false): array
    {
        $database ??= 'none';
        $redis ??= 'none';

        $sqlite = $database === 'sqlite' ? $this->sqlite($application) : [];

        if ($sqlite !== []) {
            $application->forceFill(['env_variables' => $this->defaults->fill((string) $application->env_variables, $sqlite)])->save();
        }

        $chosen = array_values(array_filter([$this->database($application, $database), $this->redis($application, $redis)]));

        foreach ($chosen as $managed) {
            $this->connections->connect($application, $managed);
        }

        if ($horizon && array_filter($chosen, fn(ManagedDatabase $managed): bool => $managed->type === DatabaseType::Redis) !== []) {
            $application->forceFill(['env_variables' => $this->defaults->fill((string) $application->env_variables, ['QUEUE_CONNECTION' => 'redis'])])->save();
        }

        return $chosen;
    }

    /**
     * @return array<string, string>
     */
    private function sqlite(Application $application): array
    {
        return match (true) {
            strtolower((string) $application->framework) === 'laravel' => ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => (new ReleasePaths($application))->shared() . '/database/database.sqlite'],
            $application->type === ApplicationType::Ruby => RailsDatabases::fromArray(((array) $application->stack)['databases'] ?? null)?->urls() ?? ['DATABASE_URL' => 'sqlite3:storage/production.sqlite3'],
            default => [],
        };
    }

    public function create(Application $application, DatabaseType $type, PrivilegeLevel $privileges = PrivilegeLevel::Standard, ?Server $on = null): ManagedDatabase
    {
        $server = $on ?? $application->server;

        return $this->creator->named($server, $type === DatabaseType::Redis ? $application->slug . '_redis' : (string) $application->slug, $type, fn(string $name): ManagedDatabase => $this->creator->create($server, $type === DatabaseType::Redis
            ? ['type' => $type, 'name' => $name, 'project_id' => $application->project_id]
            : ['type' => $type, 'name' => $name, 'db_user' => $name, 'privilege_level' => $privileges->value, 'project_id' => $application->project_id]));
    }

    /**
     * @return array{sql: ?string, redis: ?string}
     */
    public static function uses(User $user, Application $application): array
    {
        $named = function (bool $redis) use ($user, $application): ?string {
            $database = $application->databases->first(fn(ManagedDatabase $database): bool => ($database->type === DatabaseType::Redis) === $redis);

            return $database === null || app(TeamAccess::class)->canSeeDatabase($user, $database) ? $database?->name : 'another database';
        };

        return ['sql' => $named(false), 'redis' => $named(true)];
    }

    private function database(Application $application, string $choice): ?ManagedDatabase
    {
        if (str_starts_with($choice, 'existing:')) {
            return $this->existing($application->server, substr($choice, 9), self::SQL);
        }

        if (!str_starts_with($choice, 'new:')) {
            return null;
        }

        return $this->create($application, DatabaseType::from(substr($choice, 4)));
    }

    private function redis(Application $application, string $choice): ?ManagedDatabase
    {
        if (str_starts_with($choice, 'existing:')) {
            return $this->existing($application->server, substr($choice, 9), [DatabaseType::Redis]);
        }

        return $choice === 'new' ? $this->create($application, DatabaseType::Redis) : null;
    }

    /**
     * @param  list<DatabaseType>  $types
     */
    private function existing(Server $server, string $id, array $types): ?ManagedDatabase
    {
        return $this->reachable($server)
            ->whereKey($id)
            ->whereIn('type', array_map(fn(DatabaseType $type): string => $type->value, $types))
            ->first();
    }

    /**
     * @return Builder<ManagedDatabase>
     */
    private function reachable(Server $server): Builder
    {
        return ManagedDatabase::query()
            ->where('status', '!=', ManagedDatabase::FAILED)
            ->where('team_id', $server->team_id)
            ->whereHas('server', fn(Builder $query) => $query->where('status', ServerStatus::Active)->orWhere('servers.id', $server->getKey()))
            ->where(fn(Builder $either) => $either->where('server_id', $server->getKey())->orWhere('type', '!=', DatabaseType::Redis->value)->orWhere('port', '!=', ManagedDatabase::SHARED_REDIS_PORT));
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Links\LinkAddresses;
use App\Services\Links\ServerLinks;
use Illuminate\Support\Collection;

final readonly class DatabaseConnections
{
    private const LARAVEL_STYLE = ['DB_CONNECTION', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME'];

    private const SPRING_STYLE = ['SPRING_DATASOURCE_URL', 'SPRING_DATASOURCE_USERNAME'];

    public function __construct(private EnvironmentFile $environment, private ServerLinks $links, private AppSettings $settings) {}

    /**
     * @return array<string, string>
     */
    public function variables(Application $application, ManagedDatabase $database): array
    {
        [$host, $port, $password] = $this->address($application, $database);
        $style = $this->style($application);

        if ($database->type === DatabaseType::Redis) {
            return $style === 'laravel'
                ? ['REDIS_HOST' => $host, 'REDIS_PORT' => $port, 'REDIS_PASSWORD' => $password === '' ? 'null' : $password, ...$this->named($application, ['REDIS_URL'], $database, $host, $port)]
                : ['REDIS_URL' => $this->url($database, $host, $port)];
        }

        $postgres = $database->type === DatabaseType::Postgresql;
        $user = (string) $database->db_user;
        $name = (string) $database->name;

        return match ($style) {
            'laravel' => ['DB_CONNECTION' => $postgres ? 'pgsql' : 'mysql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $name, 'DB_USERNAME' => $user, 'DB_PASSWORD' => $password, ...$this->named($application, ['DB_URL', 'DATABASE_URL'], $database, $host, $port)],
            'spring' => ['SPRING_DATASOURCE_URL' => 'jdbc:' . ($postgres ? 'postgresql' : 'mysql') . '://' . $host . ':' . $port . '/' . $name, 'SPRING_DATASOURCE_USERNAME' => $user, 'SPRING_DATASOURCE_PASSWORD' => $password],
            'encore' => ['DATABASE_URL' => $this->url($database, $host, $port), ...($postgres ? ['PGHOST' => $host, 'PGPORT' => $port, 'PGUSER' => $user, 'PGPASSWORD' => $password, 'PGDATABASE' => $name] : [])],
            default => ['DATABASE_URL' => $this->url($database, $host, $port)],
        };
    }

    /**
     * @return array{string, string, string}
     */
    public function address(Application $application, ManagedDatabase $database): array
    {
        return [
            ServerLinks::across($application, $database) ? LinkAddresses::of($database->server) : (string) $database->host,
            (string) $database->portForApps(),
            $database->hasPassword() ? (string) $database->db_password : '',
        ];
    }

    public function url(ManagedDatabase $database, string $host, string $port): string
    {
        $password = $database->hasPassword() ? (string) $database->db_password : '';
        $secret = $password === '' ? '' : ':' . rawurlencode($password);

        return match ($database->type) {
            DatabaseType::Redis => 'redis://' . ($secret === '' ? '' : "{$secret}@") . "{$host}:{$port}",
            default => ($database->type === DatabaseType::Postgresql ? 'postgresql' : 'mysql') . '://' . rawurlencode((string) $database->db_user) . "{$secret}@{$host}:{$port}/" . rawurlencode((string) $database->name),
        };
    }

    public function connect(Application $application, ManagedDatabase $database, bool $dead = false): void
    {
        $application->leftDatabases()->detach($database->getKey());
        $application->databases()->syncWithoutDetaching([$database->getKey()]);
        $this->write($application, $database, $dead);
        $this->links->open($application, $database);

        activity()->performedOn($application)->withProperties(['database' => $database->name, 'type' => $database->type?->value])->log('database_connected');
    }

    public function detach(Application $application, ManagedDatabase $database): void
    {
        $application->databases()->detach($database->getKey());

        if (ServerLinks::across($application, $database) && $application->server !== null && $database->server !== null) {
            $this->links->settle($database->server, $application->server);
        }
    }

    public function disconnect(Application $application, ManagedDatabase $database): void
    {
        $this->detach($application, $database);

        activity()->performedOn($application)->withProperties(['database' => $database->name, 'type' => $database->type?->value])->log('database_disconnected');
    }

    public function leave(Application $application, ManagedDatabase $database): void
    {
        $runsWith = $this->settings->restarts($application) && $this->runsWith($application, $database);
        $this->disconnect($application, $database);
        !$runsWith || $application->leftDatabases()->attach($database->getKey(), ['left_at' => now()]);
    }

    public function tidy(Application $application): void
    {
        $application->leftDatabases()->get()
            ->reject(fn(ManagedDatabase $database): bool => $this->runsWith($application, $database))
            ->each(fn(ManagedDatabase $database) => $application->leftDatabases()->detach($database->getKey()));
    }

    /**
     * @return Collection<int, Application>
     */
    public function runningWith(ManagedDatabase $database): Collection
    {
        return $database->leftBy()->with(['server', 'team'])->orderBy('name')->get()->filter(fn(Application $application): bool => $this->settings->restarts($application))->values();
    }

    public function follow(Application $application, ?Server $left = null, bool $link = true): void
    {
        foreach ($application->databases()->with('server')->get()->reject(fn(ManagedDatabase $database): bool => $left !== null && $database->server_id === $left->getKey()) as $database) {
            $this->write($application, $database);

            if ($link) {
                $this->links->open($application, $database);
            }
        }
    }

    public function refresh(ManagedDatabase $database, bool $dead = false): void
    {
        $database->applications()->orderBy('name')->get()->each(fn(Application $application) => $this->write($application, $database, $dead));
    }

    /**
     * @return Collection<int, Application>
     */
    public function restart(ManagedDatabase $database, bool $dead = false): Collection
    {
        $left = $dead ? [] : $this->runningWith($database)->filter(fn(Application $application): bool => !AppSettings::away($application) && $this->settings->renew($application, [], $database));

        return $database->applications()->with('server')->orderBy('name')->get()->filter(function (Application $application) use ($database, $dead): bool {
            $this->write($application, $database, $dead);

            return !AppSettings::away($application) && $this->settings->renew($application, $dead ? [] : array_keys($this->variables($application, $database)));
        })->concat($left)->values();
    }

    public function behind(Application $application, ManagedDatabase $database): ?bool
    {
        return $this->settings->lacks($application, array_keys($this->variables($application, $database)));
    }

    public function write(Application $application, ManagedDatabase $database, bool $dead = false): void
    {
        $this->settings->give($application, $this->variables($application, $database), $dead);
    }

    private function runsWith(Application $application, ManagedDatabase $database): bool
    {
        return array_diff_assoc($this->variables($application, $database), $this->environment->parse($this->settings->running($application))) === [];
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function named(Application $application, array $names, ManagedDatabase $database, string $host, string $port): array
    {
        $set = array_filter($this->environment->parse((string) $application->env_variables), fn(string $value): bool => trim($value) !== '');

        return array_fill_keys(array_values(array_intersect($names, array_keys($set))), $this->url($database, $host, $port));
    }

    private function style(Application $application): string
    {
        $keys = array_keys($this->environment->parse((string) $application->env_variables));
        $framework = strtolower((string) $application->framework);

        return match (true) {
            in_array($framework, ['laravel-rust', 'laravel-go'], true) => 'url',
            $framework === 'encore' => 'encore',
            $framework === 'laravel' || array_intersect(self::LARAVEL_STYLE, $keys) !== [] => 'laravel',
            in_array($framework, ['spring-boot', 'jhipster'], true) || array_intersect(self::SPRING_STYLE, $keys) !== [] => 'spring',
            default => 'url',
        };
    }
}

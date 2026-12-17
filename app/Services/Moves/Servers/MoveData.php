<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Enums\DatabaseType;
use App\Jobs\KeepPool;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\SavedQuery;
use App\Models\Server;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DatabaseUsers;
use App\Services\Database\Pool\DatabasePools;
use App\Services\Database\PostgresVersions;
use App\Services\Database\RedisInstance;
use App\Services\Database\RedisPorts;
use App\Services\Deployment\AppAccount;
use App\Services\Deployment\ApplicationDetacher;
use App\Services\Deployment\ReleasePaths;
use App\Services\Deployment\SharedStorage;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Arr;
use RuntimeException;

final readonly class MoveData
{
    public const SHARED = 'shared';

    public const DATABASE = 'database:';

    public const FRESH = 'fresh:';

    public const SECONDS = 1200;

    private const ENGINES = ['postgresql' => 'PostgreSQL', 'mysql' => 'MySQL', 'redis' => 'Redis'];

    public function __construct(
        private SSHConnectionManager $connections,
        private ApplicationDetacher $detacher,
        private DatabaseManager $databases,
        private DatabaseUsers $users,
        private DatabasePools $pools,
        private DatabaseConnections $links,
        private RedisPorts $redisPorts,
        private MoveTransfer $transfer,
        private AppAccount $account,
    ) {}

    /**
     * @return list<string>
     */
    public static function steps(MoveCheckResult $check): array
    {
        return [
            ...($check->keepsFiles() ? [self::SHARED] : []),
            ...array_map(fn(array $database): string => ($check->away ? self::FRESH : self::DATABASE) . $database['id'], $check->databases),
        ];
    }

    public static function databaseIn(string $step): ?string
    {
        return str_starts_with($step, self::DATABASE) || str_starts_with($step, self::FRESH) ? substr($step, strpos($step, ':') + 1) : null;
    }

    /**
     * @return list<string>
     */
    public static function summary(Server $from, MoveCheckResult $check): array
    {
        $lines = array_map(fn(array $database): string => match (true) {
            $database['shared'] => "The shared Redis starts empty on the new server, since other apps' keys share it.",
            $check->away => "Its own Redis, {$database['name']}, starts empty, since {$from->name} isn't answering. Cached data, sessions and queued jobs in it don't come along.",
            $database['type'] === DatabaseType::Redis->value => "Its own Redis, {$database['name']}, with everything in it",
            default => 'The ' . (self::ENGINES[$database['type']] ?? 'SQL') . " database {$database['name']}",
        }, $check->databases);

        if ($check->files === 0 && $check->keepsFiles()) {
            $lines[] = 'The files it keeps on the server';
        }

        if ($check->files > 0) {
            $sqlite = count($check->sqlite);
            $lines[] = $check->files . ($check->files === 1 ? ' file' : ' files') . ' it keeps on the server, ' . self::size($check->bytes)
                . ($sqlite === 0 ? '' : ', with ' . $sqlite . ' SQLite ' . ($sqlite === 1 ? 'file' : 'files'));
        }

        return $lines;
    }

    public static function refusal(Application $application, Server $from, MoveCheckResult $check): ?string
    {
        $unmanaged = $check->unmanaged();

        $sql = $check->away ? array_column(array_filter($check->databases, fn(array $database): bool => $database['type'] !== DatabaseType::Redis->value), 'name') : [];

        if ($sql !== []) {
            return "{$from->name} isn't answering, so Coresmith can't copy " . Arr::join($sql, ', ', ' and ') . ' from it. Restore ' . (count($sql) === 1 ? 'it' : 'them') . " on another server and switch {$application->name} over, then move it.";
        }

        if ($unmanaged === []) {
            return null;
        }

        $engines = implode(' and ', array_map(fn(string $type): string => self::ENGINES[$type] ?? $type, $unmanaged));

        return "{$application->name}'s variables point at {$engines} on {$from->name} that Coresmith doesn't manage, so Coresmith can't copy it. Connect a database Coresmith made, or point the variables somewhere else.";
    }

    public function pause(ApplicationMove $move): void
    {
        $copy = MoveSnapshot::side($move, MoveSnapshot::FROM);
        $server = $copy?->server;

        if ($copy === null || $server === null) {
            throw new RuntimeException("Coresmith couldn't find {$move->application?->name}'s old copy.");
        }

        if ($server->unreachable_since !== null) {
            return;
        }

        try {
            $this->detacher->pause($this->connections->for($server), $copy);
        } finally {
            $this->connections->disconnect($server);
        }
    }

    public function run(ApplicationMove $move, string $step): ?string
    {
        $from = $move->fromServer;
        $to = $move->toServer;
        $application = $move->application;

        if ($from === null || $to === null || $application === null) {
            throw new RuntimeException("Coresmith couldn't find both servers for {$move->application?->name}.");
        }

        if (str_starts_with($step, self::FRESH)) {
            return $this->fresh($move, $application, substr($step, strlen(self::FRESH)));
        }

        $old = $this->connections->for($from);
        $new = $this->connections->for($to);

        try {
            $this->transfer->prepare($old, $move);
            $this->transfer->prepare($new, $move);

            return match (true) {
                $step === self::SHARED => $this->shared($move, $application, $old, $new),
                str_starts_with($step, self::DATABASE) => $this->database($move, $application, substr($step, strlen(self::DATABASE)), $old, $new),
                default => throw new RuntimeException("Coresmith doesn't know the copy step {$step}."),
            };
        } finally {
            $this->connections->disconnect($from);
            $this->connections->disconnect($to);
        }
    }

    public function clean(ApplicationMove $move): void
    {
        foreach ([$move->fromServer, $move->toServer] as $server) {
            if ($server === null || $server->unreachable_since !== null) {
                continue;
            }

            rescue(fn() => $this->transfer->clean($this->connections->for($server), $move), report: false);
            rescue(fn() => $this->connections->disconnect($server), report: false);
        }
    }

    private function shared(ApplicationMove $move, Application $application, SSHConnection $old, SSHConnection $new): ?string
    {
        $copy = MoveSnapshot::side($move, MoveSnapshot::FROM);

        if ($copy === null) {
            throw new RuntimeException("Coresmith couldn't find {$application->name}'s old copy.");
        }

        $archive = MoveTransfer::folder($move) . '/shared.tgz';
        $excludes = implode(' ', array_map(fn(string $folder): string => '--exclude=' . escapeshellarg('./' . $folder), SharedStorage::DISPOSABLE));

        $old->execute('tar -C ' . escapeshellarg((new ReleasePaths($copy))->shared()) . " {$excludes} -czf " . escapeshellarg($archive) . ' .', sudo: true, timeout: self::SECONDS)->throw();
        $this->transfer->own($old, $archive);
        $this->transfer->send($old, $new, $move, 'shared.tgz');

        $this->account->ensure($new, $application);
        $user = escapeshellarg(SafeName::assertSystemUser($application->system_user));
        $shared = escapeshellarg((new ReleasePaths($application))->shared());

        $new->execute("install -d -m 750 -o {$user} -g {$user} {$shared} && tar -xzf " . escapeshellarg($archive) . " -C {$shared} && chown -R {$user}:{$user} {$shared}", sudo: true, timeout: self::SECONDS)->throw();

        return null;
    }

    private function database(ApplicationMove $move, Application $application, string $id, ?SSHConnection $old, SSHConnection $new): string
    {
        $source = ManagedDatabase::query()->whereKey($id)->where('server_id', $move->from_server_id)->first();

        if ($source === null) {
            throw new RuntimeException("Coresmith couldn't find a database {$application->name} used on {$move->fromServer?->name}.");
        }

        $copy = ManagedDatabase::query()->where('server_id', $move->to_server_id)->where('name', $source->name)->where('type', $source->type?->value)->first()
            ?? $source->replicate(['last_offsite_at', 'last_offsite_key', 'last_offsite_error', 'last_backup_at', 'last_backup_error', 'backup_trouble_since', 'restore', 'creation_error'])->forceFill(['server_id' => $move->to_server_id, 'status' => ManagedDatabase::CREATING]);

        match (true) {
            $source->type === DatabaseType::Redis => $this->redis($move, $source, $copy, $old, $new),
            $old === null => throw new RuntimeException("{$source->name} can't be copied while {$move->fromServer?->name} isn't answering."),
            default => $this->sql($move, $source, $copy, $old, $new),
        };

        $copy->forceFill(['status' => ManagedDatabase::READY, 'creation_error' => null])->save();
        $this->pool($source, $copy, $new);
        $this->links->disconnect($application, $source);
        $this->links->connect($application, $copy);

        return (string) $copy->getKey();
    }

    private function fresh(ApplicationMove $move, Application $application, string $id): string
    {
        try {
            return $this->database($move, $application, $id, null, $this->connections->for($move->toServer));
        } finally {
            $this->connections->disconnect($move->toServer);
        }
    }

    private function sql(ApplicationMove $move, ManagedDatabase $source, ManagedDatabase $copy, SSHConnection $old, SSHConnection $new): void
    {
        $dump = $this->databases->backup($old, $source, 'move-' . now()->format('YmdHis'));
        $name = basename($dump);
        $carried = MoveTransfer::folder($move) . '/' . $name;

        $old->execute('cp ' . escapeshellarg($dump) . ' ' . escapeshellarg($carried), sudo: true, timeout: self::SECONDS)->throw();
        $this->transfer->own($old, $carried);
        $this->transfer->send($old, $new, $move, $name);

        if ($source->type === DatabaseType::Postgresql && $source->server !== null) {
            DatabaseEngine::startOn($new->server(), PostgresVersions::major(DatabaseEngine::of($source->server, $source->type)->version));
        }

        $copy->forceFill(['is_external' => $this->databases->ensureServerInstalled($new, $source->type ?? DatabaseType::Postgresql, $copy)])->save();
        $this->databases->create($new, $copy, (string) $source->db_password);

        $there = $copy->extraUsers()->pluck('name');

        foreach ($source->extraUsers->whereNotIn('name', $there) as $extra) {
            $user = $extra->replicate()->forceFill(['database_id' => $copy->getKey()]);
            $this->users->add($new, $copy, $user);
            $user->save();
        }

        $known = $copy->savedQueries()->pluck('name');
        $source->savedQueries->whereNotIn('name', $known)->each(fn(SavedQuery $query) => $query->replicate()->forceFill(['database_id' => $copy->getKey()])->save());

        $target = DatabaseManager::BACKUP_ROOT . '/' . $copy->name . '/' . $name;
        $new->execute('install -d -m 700 ' . escapeshellarg(dirname($target)) . ' && mv ' . escapeshellarg($carried) . ' ' . escapeshellarg($target), sudo: true)->throw();
        $this->databases->restore($new, $copy, $target);
    }

    private function pool(ManagedDatabase $source, ManagedDatabase $copy, SSHConnection $new): void
    {
        if ($source->pool?->state !== DatabasePool::ON) {
            return;
        }

        $pool = $this->pools->ask($copy, $source->pool->mode, min($source->pool->size, $this->pools->most($copy)));
        rescue(fn() => (new KeepPool($new->server(), $pool))->runNow());
        $copy->unsetRelation('pool');
    }

    private function redis(ApplicationMove $move, ManagedDatabase $source, ManagedDatabase $copy, ?SSHConnection $old, SSHConnection $new): void
    {
        $copy->forceFill(['is_external' => $this->databases->ensureServerInstalled($new, DatabaseType::Redis, $copy)]);

        if ($source->onSharedRedis()) {
            $copy->save();

            return;
        }

        $port = (int) $source->port;
        $taken = ManagedDatabase::query()->where('server_id', $move->to_server_id)->where('type', DatabaseType::Redis->value)->where('port', $port)->whereKeyNot($copy->getKey())->exists();
        $copy->forceFill(['port' => $taken ? $this->redisPorts->next($move->toServer ?? throw new RuntimeException('The new server is gone.')) : $port])->save();
        $this->redisPorts->confirm($new, $copy);

        if ($old === null) {
            $this->databases->create($new, $copy, (string) $source->db_password);

            return;
        }

        $dump = MoveTransfer::folder($move) . '/redis-' . $source->getKey() . '.rdb';
        $old->executeWithInput('{ IFS= read -r REDISCLI_AUTH || [ -n "$REDISCLI_AUTH" ]; } && export REDISCLI_AUTH && redis-cli -p ' . $port . ' SAVE', (string) $source->db_password . "\n", sudo: true)->throw();
        $old->execute('cp ' . escapeshellarg(RedisInstance::dataPath($port) . '/dump.rdb') . ' ' . escapeshellarg($dump), sudo: true)->throw();
        $this->transfer->own($old, $dump);
        $this->transfer->send($old, $new, $move, basename($dump));

        $this->databases->create($new, $copy, (string) $source->db_password);
        $this->databases->restoreRedis($new, $copy->fresh() ?? $copy, $dump);
    }

    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => round($bytes / 1024 ** 3, 1) . ' GB',
            $bytes >= 1024 ** 2 => round($bytes / 1024 ** 2, 1) . ' MB',
            default => max(1, (int) round($bytes / 1024)) . ' KB',
        };
    }
}

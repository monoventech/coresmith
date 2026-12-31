<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Enums\DatabaseType;
use App\Exceptions\EngineBusy;
use App\Exceptions\ReplicaRefused;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineSettings;
use App\Services\Database\History\PostgresHistory;
use App\Services\Database\PostgresRepository;
use App\Services\Database\PostgresVersions;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class PostgresReplica extends ReplicaEngine
{
    private const BUSY_SECONDS = 20;

    private const MOST_KEPT_MB = 10240;

    private const FEWEST_KEPT_MB = 1024;

    private const PACKAGES = ['vector' => ['postgresql-%d-pgvector', 'pgvector_%d'], 'postgis' => ['postgresql-%d-postgis-3', null]];

    public function keepHistoryReady(SSHConnection $connection, bool $on, ?int $major = null, bool $fresh = false): void
    {
        $work = PostgresReplicaScripts::WORK;

        if ($fresh) {
            app(PostgresHistory::class)->empty($connection);
        }

        if ($on) {
            app(PostgresHistory::class)->prepare($connection);
            $connection->execute("install -d -m 700 {$work} && install -m 600 /dev/null {$work}/archive.next", sudo: true)->throw();
            $connection->uploadContent(PostgresHistory::archiveLines(), "{$work}/archive.next");
            $connection->execute("mv -f {$work}/archive.next {$work}/archive", sudo: true)->throw();
        } else {
            $connection->execute("rm -f {$work}/archive", sudo: true)->throw();
        }

        $major === null || $this->run($connection, PostgresReplicaScripts::READY, self::STEP_SECONDS, (string) $major)->throw();
    }

    public function facts(SSHConnection $connection): EngineFacts
    {
        return EngineFacts::from($this->run($connection, PostgresReplicaScripts::FACTS, self::LOOK_SECONDS)->throw()->output);
    }

    public function refusal(EngineFacts $facts, string $server, string $engine): ?string
    {
        return match (true) {
            $facts->folders > 0 || $facts->elsewhere => "PostgreSQL on {$server} keeps some of its data in other folders, and Coresmith can't copy those yet.",
            $facts->mounted => "PostgreSQL's data folder on {$server} is a disk of its own, and Coresmith can't make a replica of it yet.",
            $facts->records === 'minimal' => "PostgreSQL on {$server} has wal_level set to minimal, which records too little for a replica. Set it to replica, then try again.",
            default => null,
        };
    }

    public function restarts(EngineFacts $facts): bool
    {
        return false;
    }

    public function allow(SSHConnection $connection, EngineFacts $facts, #[\SensitiveParameter] string $password, string $word): void
    {
        $result = $connection->executeWithInput($this->command($connection->server(), PostgresReplicaScripts::ALLOW, [(string) $facts->major, (string) self::kept($facts->diskMb())]), $password . "\n", self::SWITCH_SECONDS, sudo: true);

        if (!$result->successful()) {
            throw new ReplicaRefused("PostgreSQL on {$connection->server()->name} refused the replica's user." . $this->detail($result->output, 'refused'));
        }
    }

    public function prepare(SSHConnection $connection, EngineFacts $facts, bool $clear = true): void
    {
        $server = $connection->server();
        $major = (string) $facts->major;

        if ($clear && !$this->run($connection, PostgresReplicaScripts::CLEAR, self::SWITCH_SECONDS, $major)->successful()) {
            throw new ReplicaRefused("{$server->name} already has PostgreSQL databases that Coresmith didn't make, so it can't hold a replica. Pick another server.");
        }

        $shipped = PostgresVersions::redHat($server) && $facts->major === PostgresVersions::shippedOn($server);
        $packages = array_values(array_filter([
            ...($shipped ? ['postgresql-server', 'postgresql-contrib'] : (PostgresVersions::redHat($server) ? ["postgresql{$major}-server", "postgresql{$major}-contrib"] : ["postgresql-{$major}"])),
            ...array_map(fn(string $name): ?string => sprintf((string) (self::PACKAGES[$name][PostgresVersions::redHat($server) ? 1 : 0] ?? ''), $facts->major), array_intersect(array_keys(self::PACKAGES), $facts->extensions)),
        ]));
        $repository = (PostgresVersions::redHat($server) ? PostgresRepository::RED_HAT : PostgresRepository::FUNCTIONS) . ($shipped ? "from=appstream\n" : "repository {$major}\n");
        $result = $this->run($connection, $repository . 'packages "$@" || exit 3', self::INSTALL_SECONDS, ...$packages);

        if (!$result->successful()) {
            throw new ReplicaRefused("Coresmith couldn't install PostgreSQL {$major} on {$server->name}." . $this->detail($result->output, 'install'));
        }
    }

    public function copy(SSHConnection $connection, EngineFacts $facts, string $from, int $serverMb, #[\SensitiveParameter] string $password, string $word, bool $aside, bool $tight): void
    {
        $settings = (new EngineSettings(EngineSettings::suggested(DatabaseType::Postgresql, $serverMb)->memoryMb, $facts->least['max_connections'] ?? EngineSettings::usualConnections(DatabaseType::Postgresql)))->postgres($serverMb);
        $lines = implode('', array_map(fn(string $name, string|int $value): string => "{$name} = '{$value}'\n", array_keys([...$facts->least, ...$settings]), [...$facts->least, ...$settings]));
        $work = PostgresReplicaScripts::WORK;

        $connection->execute('systemctl stop ' . PostgresReplicaScripts::UNIT . " 2>/dev/null; install -d -m 700 {$work} && rm -f {$work}/said {$work}/log && install -m 600 /dev/null {$work}/least && install -m 600 /dev/null {$work}/copy && install -o postgres -g postgres -m 600 /dev/null ~postgres/coresmith-replica.pass", sudo: true)->throw();
        $home = trim($connection->execute('echo ~postgres', sudo: true)->throw()->output);
        $connection->uploadContent($lines, "{$work}/least");
        $connection->uploadContent("*:5432:*:coresmith_replica:{$password}\n", "{$home}/coresmith-replica.pass");
        $connection->uploadContent($this->script($connection->server(), PostgresReplicaScripts::COPY), "{$work}/copy");

        $connection->execute(implode(' ', array_map(escapeshellarg(...), [
            'systemd-run', '--quiet', '--collect', '--unit=' . PostgresReplicaScripts::UNIT, '--setenv=HOME=/root',
            '--property=Nice=10', '--property=RuntimeMaxSec=' . self::COPY_SECONDS, '--property=KillMode=process',
            'bash', "{$work}/copy", (string) $facts->major, $from, "{$work}/least", $aside ? '1' : '0', $tight ? '1' : '0',
        ])), sudo: true)->throw();
    }

    public function watch(SSHConnection $connection, int $major, string $other): void
    {
        $connection->executeWithInput($this->command($connection->server(), PostgresReplicaScripts::WATCH, [(string) $major, $other]), PostgresReplicaScripts::GUARD, self::LOOK_SECONDS, sudo: true)->throw();
    }

    public function look(SSHConnection $connection): ReplicaReading
    {
        return ReplicaReading::from($this->unrecorded($connection, PostgresReplicaScripts::LOOK)->throw()->output);
    }

    public function lookAtReplica(SSHConnection $connection, int $major): CopyReading
    {
        return CopyReading::from($this->unrecorded($connection, PostgresReplicaScripts::LOOK_AT_REPLICA, (string) $major)->throw()->output);
    }

    public function stop(SSHConnection $connection, int $major): string
    {
        $result = $this->run($connection, PostgresReplicaScripts::STOP, self::STEP_SECONDS, (string) $major, DatabaseManager::LOCK, DatabaseManager::LOAD_LOCK, (string) self::BUSY_SECONDS);

        if (preg_match('/^' . PostgresReplicaScripts::SAYS . ' stopped ([0-9A-F]+\/[0-9A-F]+)$/m', $result->output, $at) === 1) {
            return $at[1];
        }

        $server = $connection->server()->name;

        throw match (true) {
            $this->says($result->output, 'busy') => new EngineBusy,
            $this->says($result->output, 'elsewhere') => new ReplicaRefused("PostgreSQL on {$server} isn't the live one any more, so nothing changed."),
            $this->says($result->output, 'down') => new ReplicaRefused("PostgreSQL on {$server} stopped, but not cleanly, and it didn't start again. Read its log, or switch to the replica."),
            default => new ReplicaRefused("PostgreSQL on {$server} didn't stop cleanly, so Coresmith started it again and nothing changed."),
        };
    }

    public function promote(SSHConnection $connection, int $major, ?string $upTo, int $diskMb, ?string $events = null): TakeOver
    {
        $result = $this->run($connection, PostgresReplicaScripts::PROMOTE, self::STEP_SECONDS, (string) $major, $upTo ?? '-', (string) self::kept($diskMb));

        if (preg_match('/^' . PostgresReplicaScripts::SAYS . ' live (\d+)$/m', $result->output, $last) === 1) {
            return new TakeOver($last[1] === '0' ? null : CarbonImmutable::createFromTimestamp((int) $last[1]));
        }

        $server = $connection->server()->name;

        throw new ReplicaRefused(match (true) {
            $this->says($result->output, 'behind') => "The replica on {$server} didn't get the last changes within a minute, so nothing changed.",
            $this->says($result->output, 'elsewhere') => "PostgreSQL on {$server} doesn't run as a replica, so nothing changed.",
            default => "The replica on {$server} couldn't take over." . $this->detail($result->output, 'refused'),
        });
    }

    public function startAgain(SSHConnection $connection, int $major): void
    {
        $this->run($connection, PostgresReplicaScripts::AGAIN, self::STEP_SECONDS, (string) $major)->throw();
    }

    public function follow(SSHConnection $connection, int $major, string $from, ?string $at): void
    {
        $result = $this->run($connection, PostgresReplicaScripts::FOLLOW, self::STEP_SECONDS, (string) $major, $from);

        if (!$this->says($result->output, 'follows')) {
            throw new ReplicaRefused("PostgreSQL on {$connection->server()->name} didn't start as the replica." . $this->detail($result->output, 'refused'));
        }
    }

    public function fence(SSHConnection $connection, int $major): void
    {
        $result = $this->run($connection, PostgresReplicaScripts::FENCE, self::STEP_SECONDS, (string) $major);

        if (!$this->says($result->output, 'fenced')) {
            throw new ReplicaRefused("PostgreSQL on {$connection->server()->name} doesn't answer, and Coresmith couldn't stop it, so nothing changed. Stop it or turn that server off, then try again.");
        }
    }

    public function release(SSHConnection $connection): void
    {
        $this->run($connection, PostgresReplicaScripts::RELEASE, self::LOOK_SECONDS)->throw();
    }

    public function forbid(SSHConnection $connection, int $major): void
    {
        $this->run($connection, PostgresReplicaScripts::FORBID, self::SWITCH_SECONDS, (string) $major)->throw();
    }

    public function forget(SSHConnection $connection, int $major, bool $left): void
    {
        $packages = PostgresVersions::redHat($connection->server()) ? PostgresRepository::RED_HAT : '';
        $result = $this->run($connection, $packages . PostgresReplicaScripts::FORGET, self::INSTALL_SECONDS, (string) $major, $left ? '1' : '0');

        if (!$result->successful() && !$this->says($result->output, 'elsewhere')) {
            $result->throw();
        }
    }

    public function sweep(SSHConnection $connection, int $major, int $days = PostgresReplicaScripts::ASIDE_DAYS): void
    {
        $this->run($connection, PostgresReplicaScripts::SWEEP, self::SWITCH_SECONDS, (string) $major, (string) $days)->throw();
    }

    private static function kept(int $diskMb): int
    {
        return max(self::FEWEST_KEPT_MB, min(self::MOST_KEPT_MB, intdiv($diskMb, 10)));
    }

    private function run(SSHConnection $connection, string $script, int $seconds, string ...$arguments): SSHResult
    {
        return $connection->execute($this->command($connection->server(), $script, $arguments), sudo: true, timeout: $seconds);
    }

    private function unrecorded(SSHConnection $connection, string $script, string ...$arguments): SSHResult
    {
        return $connection->execute($this->command($connection->server(), $script, $arguments), sudo: true, timeout: self::LOOK_SECONDS, record: false);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function command(Server $server, string $script, array $arguments): string
    {
        return 'bash -c ' . implode(' ', array_map(escapeshellarg(...), [$this->script($server, $script), 'replica', ...$arguments]));
    }

    private function script(Server $server, string $script): string
    {
        return PostgresReplicaScripts::START . (PostgresVersions::redHat($server) ? PostgresReplicaScripts::RED_HAT : PostgresReplicaScripts::DEBIAN) . $script;
    }

    private function says(string $output, string $word): bool
    {
        return preg_match('/^' . PostgresReplicaScripts::SAYS . " {$word}\\b/m", $output) === 1;
    }

    private function detail(string $output, string $word): string
    {
        $said = preg_match('/^' . PostgresReplicaScripts::SAYS . " {$word} (.+)$/m", $output, $match) === 1 ? trim((string) preg_replace('/^(?:E|Err|FATAL|PANIC|ERROR|Error|psql): *(?:error: )?/', '', $match[1])) : '';

        return $said === '' ? '' : ' It said: ' . Str::limit($said, 200);
    }
}

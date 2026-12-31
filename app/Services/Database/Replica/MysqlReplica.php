<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Enums\DatabaseType;
use App\Exceptions\EngineBusy;
use App\Exceptions\EngineSettingsRefused;
use App\Exceptions\ReplicaRefused;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineSettings;
use App\Services\Database\EngineTuner;
use App\Services\Database\History\MysqlHistory;
use App\Services\Database\History\MysqlHistoryScripts;
use App\Services\Database\MysqlDriver;
use App\Services\Database\MysqlOracle;
use App\Services\Database\MysqlVersions;
use App\Services\Server\PackageManagerFactory;
use App\Services\Server\PackageNames;
use App\Services\Server\ServerMemory;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class MysqlReplica extends ReplicaEngine
{
    private const BUSY_SECONDS = 20;

    private const POSITION = '[^\s:]+\.\d+:\d+';

    private const PATIENCE_SECONDS = 1200;

    public function __construct(private readonly MysqlDriver $mysql, private readonly EngineTuner $tuner) {}

    public function facts(SSHConnection $connection): EngineFacts
    {
        return EngineFacts::from($this->run($connection, MysqlReplicaScripts::FACTS, self::LOOK_SECONDS)->throw()->output);
    }

    public function refusal(EngineFacts $facts, string $server, string $engine): ?string
    {
        $table = explode(' ', $facts->notes['table'] ?? '', 2);

        return match (true) {
            $facts->folders > 0 || $facts->elsewhere => "{$engine} on {$server} keeps some of its data in other folders, and Coresmith can't copy those yet.",
            $facts->mounted => "{$engine}'s data folder on {$server} is a disk of its own, and Coresmith can't make a replica of it yet.",
            isset($facts->notes['bare']) => "{$engine} on {$server} came without mysql_clone, the plugin that copies it while it runs. Install {$engine} from its usual packages, then try again.",
            $facts->records === 'off' && $engine !== 'MariaDB' => "{$engine} on {$server} has its binary log turned off (skip-log-bin or disable-log-bin in its settings), and a replica follows that log. Take that out and restart {$engine}, then try again.",
            !in_array($facts->records, ['off', 'ROW'], true) => "{$engine} on {$server} has binlog_format set to {$facts->records}, which a replica can't follow safely. Set it to ROW, then try again.",
            isset($facts->notes['hidden']) => "{$engine} on {$server} encrypts its binary log, so a replica can't be made of it.",
            isset($facts->notes['upstream']) => "{$engine} on {$server} follows another server itself, so a replica of it would follow both. Stop that, then try again.",
            isset($facts->notes['partial']) => "{$engine} on {$server} leaves some databases out of its binary log (binlog-do-db or binlog-ignore-db), so a replica would miss changes. Take that out, then try again.",
            ($facts->notes['late'] ?? null) === 'unread' => "{$engine} on {$server} doesn't read Coresmith's settings, because its own settings file leaves their folder out. Put {$engine}'s usual settings file back, then try again.",
            isset($facts->notes['late']) => "{$engine} on {$server} gets {$facts->notes['late']} from a settings file that overrules Coresmith's, so a switch to the replica wouldn't be safe. Take that line out, then try again.",
            count($table) === 2 => Str::limit($table[0], 120) . " uses {$table[1]}, and a replica can't follow that kind of table safely. Change it to InnoDB (ALTER TABLE {$table[0]} ENGINE=InnoDB), then try again.",
            default => null,
        };
    }

    public function restarts(EngineFacts $facts): bool
    {
        return $facts->records === 'off';
    }

    public function allow(SSHConnection $connection, EngineFacts $facts, #[\SensitiveParameter] string $password, string $word): void
    {
        $server = $connection->server();

        if (MysqlDriver::isMariaDb($server->os_name)) {
            $this->bringTool($connection);
            $this->restarts($facts) && $this->turnLogOn($connection);
        }

        $this->keep($connection, 'client', $this->client($server, $password));
        $this->keep($connection, 'word', $word . "\n");
        $result = $connection->executeWithInput($this->command($server, MysqlReplicaScripts::ALLOW, []), $this->user($server, $password), self::SWITCH_SECONDS, sudo: true);

        if (str_contains($result->output, 'refused port 3309')) {
            throw new ReplicaRefused('Port ' . MysqlReplicaScripts::STREAM_PORT . " on {$server->name} is taken by another program, and the copy needs it for a few minutes. Stop that program, then try again.");
        }

        if (!$this->says($result->output, 'allowed')) {
            throw new ReplicaRefused("{$this->engine($server)} on {$server->name} refused the replica's user." . $this->detail($result->output, 'refused'));
        }
    }

    public function prepare(SSHConnection $connection, EngineFacts $facts, bool $clear = true): void
    {
        $server = $connection->server();
        $engine = $this->engine($server);

        $ours = in_array(DatabaseType::Mysql->value, (array) (((array) $server->meta)['installed_databases'] ?? []), true);

        if ($clear && $this->says($this->run($connection, MysqlReplicaScripts::CLEAR, self::LOOK_SECONDS, $ours ? '1' : '0')->output, 'taken')) {
            throw new ReplicaRefused("{$engine} on {$server->name} wasn't installed by Coresmith or already holds databases, so {$server->name} can't keep a replica. Pick another server.");
        }

        $release = $facts->notes['release'] ?? null;
        $stream = MysqlVersions::stream($server, $release);
        $major = MysqlVersions::major($release);
        $modules = match (true) {
            $stream !== null => 'dnf -y -q module enable ' . escapeshellarg($stream),
            MysqlVersions::modular($server) => 'dnf -y -q module reset mysql',
            default => null,
        };
        $modules === null || $connection->execute($modules, sudo: true, timeout: self::INSTALL_SECONDS)->throw();
        $package = (string) PackageNames::on($server, 'mysql-server');
        $install = PackageManagerFactory::for($server)->install([$package]);
        $install = match (true) {
            MysqlVersions::fromOracle($server) && $major !== null && MysqlVersions::startsOn($server, $major) => MysqlOracle::install($major),
            MysqlVersions::fromOracle($server) => MysqlOracle::clear() . " && {$install}",
            $stream !== null => "{$install} && dnf -y -q distro-sync " . MysqlVersions::PACKAGES,
            default => $install,
        };
        $result = $connection->execute($install, sudo: true, timeout: self::INSTALL_SECONDS);

        if (!$result->successful()) {
            throw new ReplicaRefused("Coresmith couldn't install {$engine} on {$server->name}. It said: " . Str::limit(trim((string) Str::afterLast(trim($result->output), "\n")), 200));
        }

        $clear && $connection->execute('install -d -m 700 ' . MysqlReplicaScripts::WORK . ' && touch ' . MysqlReplicaScripts::WORK . '/ours', sudo: true)->throw();
        MysqlDriver::isMariaDb($server->os_name) && $this->bringTool($connection);
        $there = $this->facts($connection);
        $mismatch = $this->mismatch($facts, $there, $connection);
        $mismatch === null || throw new ReplicaRefused("{$server->name} got {$engine} {$mismatch}. A replica needs the same version, so update {$engine} on the server that runs the older one, then try again.");

        if ($clear && !isset($there->notes['replica'])) {
            $this->settle($connection, $facts);
        }
    }

    private function mismatch(EngineFacts $live, EngineFacts $there, SSHConnection $connection): ?string
    {
        $theirs = (string) ($live->notes['release'] ?? '');
        $ours = trim($connection->execute('{ mariadbd --version || mysqld --version || /usr/libexec/mysqld --version || /usr/libexec/mariadbd --version; } 2> /dev/null | head -n 1', sudo: true)->output);
        $version = fn(string $said): array => preg_match('/(\d+)\.(\d+)\.(\d+)/', $said, $parts) === 1 ? array_map(intval(...), array_slice($parts, 1)) : [];
        [$a, $b] = [$version($theirs), $version($ours)];

        if ($a === [] || $b === []) {
            return null;
        }

        $exact = !str_contains(strtolower($theirs), 'maria') && version_compare(implode('.', $a), '8.0.37', '<');

        return array_slice($a, 0, $exact ? 3 : 2) === array_slice($b, 0, $exact ? 3 : 2) ? null : implode('.', $b) . ', and the live server runs ' . implode('.', $a);
    }

    public function copy(SSHConnection $connection, EngineFacts $facts, string $from, int $serverMb, #[\SensitiveParameter] string $password, string $word, bool $aside, bool $tight): void
    {
        $server = $connection->server();
        $work = MysqlReplicaScripts::WORK;
        $connection->execute('systemctl stop ' . MysqlReplicaScripts::UNIT . " 2>/dev/null; install -d -m 700 {$work}", sudo: true)->throw();
        $this->keep($connection, 'client', $this->client($server, $password));
        $this->keep($connection, 'word', $word . "\n");
        $this->keep($connection, 'carry', (string) base64_decode($facts->notes['carry'] ?? '', true));
        $this->keep($connection, 'root', (string) base64_decode($facts->notes['root'] ?? '', true));
        $this->keep($connection, 'settings', (string) base64_decode($facts->notes['settings'] ?? '', true));
        $this->keep($connection, 'copy', MysqlReplicaScripts::START . MysqlReplicaScripts::COPY);

        $connection->execute(implode(' ', array_map(escapeshellarg(...), [
            'systemd-run', '--quiet', '--collect', '--unit=' . MysqlReplicaScripts::UNIT, '--setenv=HOME=/root',
            '--property=Nice=10', '--property=RuntimeMaxSec=' . self::COPY_SECONDS, '--property=KillMode=process',
            '/usr/bin/env', 'bash', "{$work}/copy", ...$this->places($server), $from, $aside ? '1' : '0', $tight ? '1' : '0',
            (string) (($facts->least['server_id'] ?? 1) + 1), $facts->notes['events'] ?? 'ON',
            (string) $facts->bytes, $this->mysql->carriedFile($server->os_name),
        ])), sudo: true)->throw();
    }

    public function watch(SSHConnection $connection, int $major, string $other): void
    {
        $connection->executeWithInput($this->command($connection->server(), MysqlReplicaScripts::WATCH, [$other]), MysqlReplicaScripts::GUARD, self::LOOK_SECONDS, sudo: true)->throw();
    }

    public function look(SSHConnection $connection): ReplicaReading
    {
        return ReplicaReading::from($this->unrecorded($connection, MysqlReplicaScripts::LOOK)->throw()->output);
    }

    public function lookAtReplica(SSHConnection $connection, int $major): CopyReading
    {
        return CopyReading::from($this->unrecorded($connection, MysqlReplicaScripts::LOOK_AT_REPLICA)->throw()->output);
    }

    public function stop(SSHConnection $connection, int $major): string
    {
        $result = $this->run($connection, MysqlReplicaScripts::STOP, self::STEP_SECONDS, DatabaseManager::LOCK, DatabaseManager::LOAD_LOCK, (string) self::BUSY_SECONDS);

        if (preg_match('/^' . PostgresReplicaScripts::SAYS . ' stopped (' . self::POSITION . ')$/m', $result->output, $at) === 1) {
            return $at[1];
        }

        $server = $connection->server();
        $engine = $this->engine($server);

        throw match (true) {
            $this->says($result->output, 'busy') => new EngineBusy,
            $this->says($result->output, 'elsewhere') => new ReplicaRefused("{$engine} on {$server->name} isn't the live one any more, so nothing changed."),
            $this->says($result->output, 'behind') => new ReplicaRefused("The replica didn't get the last changes within a minute, so nothing changed."),
            default => new ReplicaRefused("{$engine} on {$server->name} didn't stop, so nothing changed."),
        };
    }

    public function promote(SSHConnection $connection, int $major, ?string $upTo, int $diskMb, ?string $events = null): TakeOver
    {
        $result = $this->run($connection, MysqlReplicaScripts::PROMOTE, self::TAKEOVER_SECONDS, $upTo ?? '-', $events ?? '-', (string) self::PATIENCE_SECONDS);

        if (preg_match('/^' . PostgresReplicaScripts::SAYS . ' live (\d+) (' . self::POSITION . ')(?: (' . self::POSITION . '|-))?$/m', $result->output, $took) === 1) {
            return new TakeOver($took[1] === '0' ? null : CarbonImmutable::createFromTimestamp((int) $took[1]), $took[2], ($took[3] ?? '-') === '-' ? null : $took[3]);
        }

        $server = $connection->server();

        throw new ReplicaRefused(match (true) {
            $this->says($result->output, 'behind') => "The replica on {$server->name} didn't get the last changes within a minute, so nothing changed.",
            $this->says($result->output, 'elsewhere') => "{$this->engine($server)} on {$server->name} doesn't run as a replica, so nothing changed.",
            $this->says($result->output, 'down') => "{$this->engine($server)} on {$server->name} doesn't start, so it can't take over. Nothing changed.",
            $this->says($result->output, 'stalled') => "The replica on {$server->name} still has changes to apply and stopped getting through them, so nothing changed. Try again in a few minutes.",
            $this->says($result->output, 'stuck') => "The replica on {$server->name} stopped applying changes, so taking over now would lose some. Nothing changed." . $this->detail($result->output, 'stuck'),
            default => "The replica on {$server->name} couldn't take over." . $this->detail($result->output, 'refused'),
        });
    }

    public function startAgain(SSHConnection $connection, int $major): void
    {
        $this->run($connection, MysqlReplicaScripts::AGAIN, self::STEP_SECONDS)->throw();
    }

    public function follow(SSHConnection $connection, int $major, string $from, ?string $at): void
    {
        $result = $this->run($connection, MysqlReplicaScripts::FOLLOW, self::STEP_SECONDS, $from, $at ?? '-');

        if (!$this->says($result->output, 'follows')) {
            throw new ReplicaRefused("{$this->engine($connection->server())} on {$connection->server()->name} didn't start as the replica." . $this->detail($result->output, 'refused'));
        }
    }

    public function fence(SSHConnection $connection, int $major): void
    {
        if (!$this->says($this->run($connection, MysqlReplicaScripts::FENCE, self::STEP_SECONDS)->output, 'fenced')) {
            throw new ReplicaRefused("{$this->engine($connection->server())} on {$connection->server()->name} doesn't answer, and Coresmith couldn't stop it, so nothing changed. Stop it or turn that server off, then try again.");
        }
    }

    public function release(SSHConnection $connection): void {}

    public function forbid(SSHConnection $connection, int $major): void
    {
        $result = $this->run($connection, MysqlReplicaScripts::FORBID, self::SWITCH_SECONDS, $this->mysql->historyFile($connection->server()->os_name))->throw();

        if ($this->says($result->output, 'handed')) {
            $connection->execute('bash -c ' . escapeshellarg(MysqlHistoryScripts::OFF), sudo: true, timeout: self::LOOK_SECONDS)->throw();
        }
    }

    public function forget(SSHConnection $connection, int $major, bool $left): void
    {
        $debian = in_array($connection->server()->os_name, ['ubuntu', 'debian'], true);
        $names = $debian ? ['mysql-server*', 'mysql-client*', 'default-mysql-server*', 'mariadb-server*', 'mariadb-backup'] : ['mysql*-server', 'mariadb*-server', 'mariadb*-backup'];
        $result = $this->run($connection, (MysqlVersions::fromOracle($connection->server()) ? MysqlOracle::functions() : '') . MysqlReplicaScripts::FORGET, self::INSTALL_SECONDS, $left ? '1' : '0', ...$names);

        if (!$result->successful() && !$this->says($result->output, 'elsewhere')) {
            $result->throw();
        }
    }

    public function sweep(SSHConnection $connection, int $major, int $days = PostgresReplicaScripts::ASIDE_DAYS): void
    {
        $this->run($connection, MysqlReplicaScripts::SWEEP, self::SWITCH_SECONDS, (string) $days)->throw();
    }

    private function settle(SSHConnection $connection, EngineFacts $facts): void
    {
        $server = $connection->server();
        $unit = MysqlDriver::unit($server->os_name);
        $memory = ServerMemory::mb($server);

        $connection->execute($this->mysql->bindFirst($unit), sudo: true)->throw();
        $connection->execute($this->mysql->start($unit), sudo: true, timeout: self::STEP_SECONDS)->throw();
        $connection->execute($this->mysql->lockRoot(), sudo: true)->throw();
        $connection->execute($this->mysql->bindToLoopback($unit), sudo: true)->throw();

        try {
            $this->tuner->apply($connection, DatabaseType::Mysql, new EngineSettings(EngineSettings::suggested(DatabaseType::Mysql, $memory)->memoryMb, $facts->least['max_connections'] ?? EngineSettings::usualConnections(DatabaseType::Mysql)), $memory);
        } catch (EngineSettingsRefused | EngineBusy) {
            return;
        }
    }

    private function turnLogOn(SSHConnection $connection): void
    {
        try {
            $this->tuner->record($connection, $this->mysql->replicaFile($connection->server()->os_name), MysqlHistory::SETTINGS, 'SELECT @@log_bin', restart: true);
        } catch (EngineSettingsRefused $refused) {
            throw new ReplicaRefused($refused->getMessage());
        }
    }

    private function bringTool(SSHConnection $connection): void
    {
        $result = $connection->execute('bash -c ' . escapeshellarg(MysqlHistoryScripts::INSTALL), sudo: true, timeout: self::INSTALL_SECONDS);

        if (!$result->successful()) {
            throw new ReplicaRefused("{$connection->server()->name} couldn't install mariadb-backup, which copies MariaDB while it runs.");
        }
    }

    private function keep(SSHConnection $connection, string $name, #[\SensitiveParameter] string $content): void
    {
        $file = MysqlReplicaScripts::WORK . "/{$name}";
        $connection->execute('install -d -m 700 ' . MysqlReplicaScripts::WORK . " && install -m 600 /dev/null {$file}", sudo: true)->throw();
        $connection->uploadContent($content, $file);
    }

    private function client(Server $server, #[\SensitiveParameter] string $password): string
    {
        return "[client]\nuser=coresmith_replica\npassword=\"{$password}\"\n" . (MysqlDriver::isMariaDb($server->os_name) ? "skip-ssl\n" : "get-server-public-key\n");
    }

    private function user(Server $server, #[\SensitiveParameter] string $password): string
    {
        $maria = MysqlDriver::isMariaDb($server->os_name);
        $secret = $maria ? "PASSWORD '*" . strtoupper(sha1(sha1($password, true))) . "'" : "'{$password}'";
        $grants = $maria ? 'REPLICATION SLAVE, BINLOG MONITOR, SLAVE MONITOR' : 'REPLICATION SLAVE, REPLICATION CLIENT, BACKUP_ADMIN';

        return implode('', array_map(
            fn(string $host): string => "CREATE USER IF NOT EXISTS 'coresmith_replica'@'{$host}' IDENTIFIED BY {$secret}; ALTER USER 'coresmith_replica'@'{$host}' IDENTIFIED BY {$secret}; GRANT {$grants} ON *.* TO 'coresmith_replica'@'{$host}';\n",
            ['localhost', '127.0.0.1'],
        ));
    }

    private function engine(Server $server): string
    {
        return MysqlDriver::isMariaDb($server->os_name) ? 'MariaDB' : 'MySQL';
    }

    /**
     * @return array{string, string}
     */
    private function places(Server $server): array
    {
        return [MysqlDriver::unit($server->os_name), $this->mysql->replicaFile($server->os_name)];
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
        return 'bash -c ' . implode(' ', array_map(escapeshellarg(...), [MysqlReplicaScripts::START . $script, 'replica', ...$this->places($server), ...$arguments]));
    }

    private function says(string $output, string $word): bool
    {
        return preg_match('/^' . PostgresReplicaScripts::SAYS . " {$word}\\b/m", $output) === 1;
    }

    private function detail(string $output, string $word): string
    {
        $said = preg_match('/^' . PostgresReplicaScripts::SAYS . " {$word} (.+)$/m", $output, $match) === 1 ? trim((string) preg_replace('/^ERROR \d+ \(\w+\)(?: at line \d+)?: */', '', $match[1])) : '';

        return $said === '' ? '' : ' It said: ' . Str::limit($said, 200);
    }
}

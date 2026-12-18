<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\TestCopies;

use App\Enums\DatabaseType;
use App\Enums\PlanFeature;
use App\Exceptions\HidingRefused;
use App\Jobs\FillNewDatabase;
use App\Jobs\GoBackInTime;
use App\Jobs\MakeTestCopy;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Billing\TeamBilling;
use App\Services\Database\Backup;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseCopies;
use App\Services\Database\DatabaseCreator;
use App\Services\Database\DatabaseData;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DataColumn;
use App\Services\Database\DataTable;
use App\Services\Database\RestorePlaces;
use App\Services\Database\RestoreProgress;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final readonly class TestCopies
{
    public const NEWEST = 'newest';

    public const NOW = 'now';

    public const MOMENT = 'moment';

    public const SOURCES = [self::NEWEST, self::NOW, self::MOMENT];

    private const ENGINES = [DatabaseType::Postgresql, DatabaseType::Mysql];

    public function __construct(
        private DatabaseCreator $creator,
        private RestorePlaces $places,
        private DatabaseBackups $backups,
        private DatabaseData $data,
        private DatabaseManager $databases,
        private DataHider $hider,
        private TestCopyGate $gate,
        private SSHConnectionManager $connections,
        private TeamBilling $billing,
    ) {}

    public function refusal(ManagedDatabase $source): ?string
    {
        return match (true) {
            !in_array($source->type, self::ENGINES, true) || !$source->takesBackups() => 'Test copies are for PostgreSQL, MySQL and MariaDB databases.',
            $source->team !== null && !$this->billing->status($source->team)->allows(PlanFeature::TestCopies) => PlanFeature::TestCopies->note(),
            default => null,
        };
    }

    /**
     * @return array{tables: list<array{schema: string|null, name: string, columns: list<string>}>, suggested: list<array{schema: string|null, table: string, column: string, as: string}>}|string
     */
    public function columns(ManagedDatabase $source): array|string
    {
        $server = $source->server;
        $tables = rescue(fn() => $this->data->tables($this->connections->for($server), $source), null, false);

        if (!is_array($tables)) {
            return "Coresmith couldn't read {$source->name}'s columns, because {$server?->name} didn't answer. Try again once it does, or use Restore as a new database for a plain copy.";
        }

        return self::listed($source->type, $tables);
    }

    /**
     * @param  list<DataTable>  $tables
     * @return array{tables: list<array{schema: string|null, name: string, columns: list<string>}>, suggested: list<array{schema: string|null, table: string, column: string, as: string}>}
     */
    public static function listed(DatabaseType $type, array $tables): array
    {
        $hideable = array_values(array_filter(array_map(fn(DataTable $table): array => [
            'schema' => $table->schema,
            'name' => $table->name,
            'columns' => array_values(array_map(fn(DataColumn $column): string => $column->name, array_filter($table->columns, fn(DataColumn $column): bool => !$table->view && DataHider::hideable($type, $column)))),
        ], $tables), fn(array $table): bool => $table['columns'] !== []));

        return ['tables' => $hideable, 'suggested' => array_map(fn(HiddenColumn $hide): array => $hide->toArray(), DataHider::suggest($type, $tables))];
    }

    /**
     * @param  list<HiddenColumn>  $hides
     */
    public function make(User $user, ManagedDatabase $source, Server $on, string $from, array $hides, ?DatabaseHistoryCopy $kept = null, ?CarbonImmutable $moment = null): ManagedDatabase
    {
        $server = $source->server;
        $backup = $from === self::NEWEST ? $this->newest($source, $on) : null;
        $back = $from === self::MOMENT && $kept !== null && $moment !== null;

        if ($from === self::NOW && !$on->is($server) && $source->team?->backupDestination === null) {
            throw ValidationException::withMessages(['from' => "A backup made now reaches another server through your bucket, and this team has none. Make the copy on {$server->name}, or connect a bucket in Settings, Team first."]);
        }

        $this->places->startOn($server, $on, $source->type, $back && !$on->is($server) ? (int) $kept->major : null);
        $stamp = $backup?->stamp ?? ($back ? $moment : CarbonImmutable::now())->setTimezone((string) config('app.timezone', 'UTC'))->format('YmdHis');
        $by = (string) $user->getKey();

        $copy = $this->creator->named($on, $source->name . '_test', $source->type, fn(string $name): ManagedDatabase => ManagedDatabase::create([
            'server_id' => $on->getKey(),
            'team_id' => $source->team_id,
            'project_id' => $source->project_id,
            'type' => $source->type,
            'name' => $name,
            'db_user' => strlen($name) <= DatabaseCopies::USER_LENGTH ? $name : 'test_' . Str::lower(Str::random(12)),
            'host' => $source->host,
            'port' => $source->port,
            'privilege_level' => $source->privilege_level,
            'extensions' => $source->extensions,
            'status' => ManagedDatabase::CREATING,
            'restore' => ['state' => 'running', 'stamp' => $stamp, 'step' => 'queued', 'copy_of' => $source->name, 'of' => (string) $source->getKey(), 'back' => $back, 'test' => true, 'safety' => null, 'error' => null, 'by' => $by, 'started_at' => now()->toIso8601String(), 'finished_at' => null],
            'branch' => ['of' => (string) $source->getKey(), 'of_name' => $source->name, 'from' => $from, 'hides' => array_map(fn(HiddenColumn $hide): array => $hide->toArray(), $hides), 'made_at' => now()->toIso8601String(), 'refreshed_at' => null],
        ]));

        $this->creator->keepInSight($copy, $user);
        activity()->performedOn($copy)->causedBy($user)->withProperties(['of' => $source->name, 'hides' => count($hides)])->log('database_test_copied');

        match (true) {
            $backup !== null => FillNewDatabase::dispatch($copy, $source, $backup->stamp, $backup->onServer() && $on->is($server) ? null : $backup->key, $backup->size, $by),
            $back => GoBackInTime::dispatch($copy, (string) $kept->getKey(), $stamp, $by),
            default => MakeTestCopy::dispatch($copy, $source, $stamp, $by),
        };

        return $copy;
    }

    public function load(SSHConnection $connection, ManagedDatabase $copy, string $working, RestoreProgress $progress): void
    {
        if (!$copy->isTestCopy()) {
            $this->databases->restore($connection, $copy, $working, anotherOwner: true);

            return;
        }

        $password = $this->gate->close($connection, $copy);

        try {
            $this->databases->restore($connection, $copy, $working, anotherOwner: true, password: $password);
            $progress->step('hiding');
            $this->hider->hide($connection, $copy, $this->hides($copy));
        } catch (Throwable $e) {
            try {
                $this->databases->empty($connection, $copy);
            } catch (Throwable $stuck) {
                report($stuck);

                throw new RuntimeException("Coresmith couldn't hide {$copy->name}'s data or empty it, so nobody can sign in to it. Delete it, then make it again.", 0, $e);
            }

            $this->gate->open($connection, $copy);

            throw $e;
        }

        $this->gate->open($connection, $copy);
        $copy->forceFill(['branch' => [...(array) $copy->branch, 'refreshed_at' => now()->toIso8601String()]])->save();
    }

    public function reason(HidingRefused $refused, ManagedDatabase $copy): string
    {
        return $refused->missing !== null
            ? "{$refused->missing} isn't in " . (((array) $copy->branch)['of_name'] ?? 'the source') . "'s data any more, so Coresmith emptied {$copy->name}. Change the hidden columns, then refresh it."
            : "Coresmith couldn't hide the columns of {$refused->table} in {$copy->name}, so it emptied the copy. The database said: {$refused->reason}. Change how they're hidden, then refresh it.";
    }

    /**
     * @return list<HiddenColumn>
     */
    public function hides(ManagedDatabase $copy): array
    {
        return array_map(HiddenColumn::from(...), array_values(array_filter((array) (((array) $copy->branch)['hides'] ?? []), is_array(...))));
    }

    public function newest(ManagedDatabase $source, Server $on): Backup
    {
        $elsewhere = !$on->is($source->server);
        $backups = collect($this->backups->list($source)->backups)->filter(fn(Backup $backup): bool => !$elsewhere || $backup->inS3())->sortByDesc('stamp');

        return $backups->first() ?? throw ValidationException::withMessages(['from' => $elsewhere
            ? "{$source->name} has no backup in your bucket yet, so a copy on {$on->name} has nothing to start from. Make it from a backup made now, or on {$source->server?->name}."
            : "{$source->name} has no finished backup yet. Make the copy from a backup made now."]);
    }
}

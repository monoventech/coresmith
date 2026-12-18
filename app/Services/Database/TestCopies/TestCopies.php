<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\TestCopies;

use App\Enums\DatabaseType;
use App\Enums\PlanFeature;
use App\Exceptions\HidingRefused;
use App\Exceptions\TestCopyStuck;
use App\Jobs\FillNewDatabase;
use App\Jobs\GoBackInTime;
use App\Jobs\MakeTestCopy;
use App\Jobs\RefreshTestCopy;
use App\Models\DatabaseHistory;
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
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\RestorePlaces;
use App\Services\Database\RestoreProgress;
use App\Services\Database\SqlAnswer;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
        private DatabaseHistories $histories,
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

        return match (true) {
            is_array($tables) => self::listed($source->type, $tables),
            $tables instanceof SqlAnswer => "Coresmith couldn't read {$source->name}'s columns. The database said: " . ($tables->error ?? 'nothing') . '. Try again in a moment, or use Restore as a new database for a plain copy.',
            default => "Coresmith couldn't read {$source->name}'s columns, because {$server?->name} didn't answer. Try again once it does, or use Restore as a new database for a plain copy.",
        };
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
            'columns' => array_values(array_map(fn(DataColumn $column): string => $column->name, array_filter($table->columns, fn(DataColumn $column): bool => !$table->view && !$table->foreign && DataHider::hideable($type, $column)))),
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

    public function kept(Server $server, ManagedDatabase $source, ?CarbonImmutable $moment): DatabaseHistoryCopy
    {
        $history = DatabaseHistory::of($server, $source->type);
        $kept = $moment === null || $history === null || $this->histories->refusal($server) !== null || $moment->lt($source->created_at) ? null : $this->histories->copyFor($history, $moment);

        return $kept ?? throw ValidationException::withMessages(['moment' => "Coresmith can't go back to that minute. Pick one it has kept."]);
    }

    /**
     * @param  list<string>  $stop
     * @param  list<HiddenColumn>|null  $hides
     */
    public function refresh(User $user, ManagedDatabase $copy, string $from, array $stop, ?array $hides): ?string
    {
        $source = $copy->testCopySource();

        if ($source === null) {
            return ((array) $copy->branch)['of_name'] . " is gone, so {$copy->name} can't be refreshed.";
        }

        $server = $copy->server;
        $refusal = $this->refusal($source);
        $refusal === null || throw ValidationException::withMessages(['from' => $refusal]);

        if ($from === self::NOW && !$server?->is($source->server) && $source->team?->backupDestination === null) {
            throw ValidationException::withMessages(['from' => "A backup made now reaches {$server?->name} through your bucket, and this team has none. Refresh it from {$source->name}'s newest backup, or connect a bucket in Settings, Team first."]);
        }

        $stamp = $from === self::NEWEST ? $this->newest($source, $server)->stamp : now()->format('YmdHis');
        $by = (string) $user->getKey();

        $claimed = $copy->newQuery()->whereKey($copy->getKey())->where(fn($query) => $query->whereNull('restore')->orWhere('restore->state', '!=', 'running'))->update(['restore' => json_encode([
            'state' => 'running', 'stamp' => $stamp, 'step' => 'queued', 'copy_of' => $source->name, 'of' => (string) $source->getKey(), 'test' => true, 'refresh' => true, 'safety' => null, 'error' => null, 'by' => $by, 'started_at' => now()->toIso8601String(), 'finished_at' => null,
        ])]);

        if ($claimed === 0) {
            return "{$copy->name} is already being filled. Try again once it's done.";
        }

        RefreshTestCopy::dispatch($copy->fresh() ?? $copy, $from, $stamp, $stop, $by, $hides === null ? null : array_map(fn(HiddenColumn $hide): array => $hide->toArray(), $hides));

        return null;
    }

    /**
     * @param  list<HiddenColumn>|null  $hides
     */
    public function load(SSHConnection $connection, ManagedDatabase $copy, string $working, RestoreProgress $progress, ?array $hides = null): void
    {
        if (!$copy->isTestCopy()) {
            $this->databases->restore($connection, $copy, $working, anotherOwner: true);

            return;
        }

        $hides ??= $this->hides($copy);
        $this->mark($copy, ['filling' => true]);
        $loading = false;

        try {
            $password = $this->gate->close($connection, $copy);
            $loading = true;
            $this->databases->restore($connection, $copy, $working, anotherOwner: true, password: $password);
            $progress->step('hiding');
            $this->hider->hide($connection, $copy, $hides, $password);
        } catch (Throwable $e) {
            $stuck = $this->abandon($connection, $copy, $loading);

            throw $stuck === null ? $e : new TestCopyStuck($stuck, 0, $e);
        }

        $this->mark($copy, ['filling' => false, 'hides' => array_map(fn(HiddenColumn $hide): array => $hide->toArray(), $hides), 'refreshed_at' => now()->toIso8601String()]);
        $this->gate->open($connection, $copy);
    }

    public function abandoned(ManagedDatabase $copy): ?string
    {
        $copy = $copy->fresh();

        if ($copy?->server === null || (((array) $copy->branch)['filling'] ?? false) !== true) {
            return null;
        }

        $this->connections->disconnect($copy->server);

        try {
            return $this->abandon($this->connections->for($copy->server), $copy, true);
        } catch (Throwable $e) {
            report($e);

            return self::stuck($copy);
        } finally {
            $this->connections->disconnect($copy->server);
        }
    }

    private function abandon(SSHConnection $connection, ManagedDatabase $copy, bool $loaded): ?string
    {
        if ($loaded) {
            try {
                $this->gate->end($connection, $copy);
                $this->databases->empty($connection, $copy);
            } catch (Throwable $e) {
                report($e);

                return self::stuck($copy);
            }
        }

        $this->mark($copy, ['filling' => false]);
        rescue(fn() => $this->gate->open($connection, $copy));

        return null;
    }

    private static function stuck(ManagedDatabase $copy): string
    {
        return "Coresmith couldn't hide {$copy->name}'s data or empty it, so nobody can sign in to it. Refresh it to try again, or delete it.";
    }

    /**
     * @param  array<string, mixed>  $branch
     */
    private function mark(ManagedDatabase $copy, array $branch): void
    {
        $copy->forceFill(['branch' => [...(array) ($copy->fresh()?->branch ?? $copy->branch), ...$branch]])->save();
    }

    public function reason(HidingRefused $refused, ManagedDatabase $copy): string
    {
        return match (true) {
            $refused->missing !== null => "{$refused->missing} isn't in " . (((array) $copy->branch)['of_name'] ?? 'the source') . "'s data any more, so Coresmith emptied {$copy->name}. Change the hidden columns, then refresh it.",
            $refused->table === null => "Coresmith couldn't hide the data in {$copy->name}, so it emptied the copy. The database said: {$refused->reason}. Refresh it to try again.",
            default => "Coresmith couldn't hide the columns of {$refused->table} in {$copy->name}, so it emptied the copy. The database said: {$refused->reason}. Change how they're hidden, then refresh it.",
        };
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

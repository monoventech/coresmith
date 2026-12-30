<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DatabaseType;
use App\Exceptions\AppWouldNotStop;
use App\Exceptions\EngineBusy;
use App\Exceptions\EngineUpgradeRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Notifications\Mail\Rows\EngineSteps;
use App\Services\Database\AppPause;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\EngineUpgraders;
use App\Services\Database\EngineWatch;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\PostgresHistory;
use App\Services\Database\QueryStats;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

final class ChangeEngineVersion implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 2700;

    /**
     * @param  list<string>  $stop
     */
    public function __construct(public readonly DatabaseEngine $engine, public readonly int $from, public readonly int $to, public readonly bool $back, public readonly array $stop)
    {
        $this->onQueue('provisioning');
    }

    public function handle(SSHConnectionManager $connections, EngineUpgraders $upgraders, DatabaseManager $databases, EngineWatch $watch): void
    {
        $server = $this->engine->server;
        $type = $this->engine->type;
        $upgrade = $upgraders->for($type);
        $progress = new EngineUpgrade($this->engine);
        $pause = AppPause::of($server?->getKey(), $this->stop, $this->databases()->map(fn(ManagedDatabase $database): string => (string) $database->getKey())->all());
        $history = DatabaseHistory::query()->where('server_id', $server?->getKey())->where('type', $type)->where('state', DatabaseHistory::ON)->first();
        $held = null;
        $error = null;
        $version = null;

        try {
            $connection = $connections->for($server);

            if (!$this->back) {
                $progress->step($type === DatabaseType::Postgresql ? 'installing' : 'checking');
                $upgrade->prepare($connection, $this->from, $this->to);
                $progress->step('backing_up');
                $this->backUp($connection, $databases);
            }

            if (!$pause->isEmpty()) {
                $progress->step('stopping');
            }

            $pause->stop();

            $progress->step('switching');
            $held = $history;
            $held === null || $type !== DatabaseType::Postgresql || app(PostgresHistory::class)->hold($connections->for($server));
            $version = $this->back ? $upgrade->goBack($connections->for($server), $this->from, $this->to) : $upgrade->upgrade($connections->for($server), $this->from, $this->to);
        } catch (EngineBusy) {
            $error = "A backup or a restore is running on {$server->name}, so nothing changed. Try again once it's done.";
        } catch (EngineUpgradeRefused | AppWouldNotStop $refused) {
            $error = $refused->getMessage();
        } catch (Throwable $e) {
            report($e);
            $error = "Coresmith lost touch with {$server->name} while it changed {$this->engine->name()}. Its page says which version it runs. " . SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e));
        }

        $earlier = ((array) $this->engine->upgrade)['kept'] ?? null;

        if ($error === null && is_int($earlier) && !in_array($earlier, [$this->from, $this->to], true)) {
            rescue(fn() => $upgrade->forget($connections->for($server), $earlier));
        }

        $held === null || rescue(fn() => app(DatabaseHistories::class)->restart($connections->for($server), $held));

        if ($server !== null && DatabasePool::onServer($server)->whereIn('state', DatabasePool::RUNNING)->exists()) {
            rescue(fn() => (new KeepPool($server))->runNow());
        }

        if ($pause->holdsAny()) {
            $error === null ? $progress->step('starting') : $progress->end('starting', EngineSteps::RUNNING);

            if (!$pause->start()) {
                $progress->end('starting', EngineSteps::FAILED);
                $error = trim("{$error} " . RestoreDatabase::APP_STAYED_DOWN);
            }
        }

        $pause->release();

        $this->databases()->each(function (ManagedDatabase $database): void {
            app(DatabaseHealth::class)->forget($database);
            app(QueryStats::class)->forget($database);
        });
        $progress->finish($error, $version);
        $error === null && app(DatabaseReplicas::class)->makeAgain($server, $type);
        rescue(fn() => $watch->check($connections->for($server)), report: false);
        $connections->disconnect($server);
    }

    public function failed(?Throwable $exception): void
    {
        $to = app(EngineUpgraders::class)->for($this->engine->type)->label($this->to);
        (new EngineUpgrade($this->engine))->finish("The change to {$this->engine->name()} {$to} stopped before it finished, and apps Coresmith stopped may still be stopped. Open {$this->engine->server?->name}'s databases to see which version runs.");
    }

    private function backUp(SSHConnection $connection, DatabaseManager $databases): void
    {
        $stamp = now()->format('YmdHis');

        foreach ($this->databases() as $database) {
            try {
                $path = $databases->backup($connection, $database, $stamp);
            } catch (RuntimeException $e) {
                throw new EngineUpgradeRefused("Coresmith couldn't back up {$database->name} first, so nothing changed. " . SSHCommandFailedException::reason($e));
            }

            $database->forceFill(['last_backup_at' => now(), 'last_backup_error' => null])->save();
            rescue(fn() => $databases->prune($connection, $database, $path), report: false);
        }
    }

    /**
     * @return Collection<int, ManagedDatabase>
     */
    private function databases(): Collection
    {
        return ManagedDatabase::query()->where('server_id', $this->engine->server_id)->where('type', $this->engine->type)->where('status', ManagedDatabase::READY)->where('is_external', false)->orderBy('name')->get();
    }
}

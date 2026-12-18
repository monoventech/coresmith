<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\EngineBusy;
use App\Exceptions\EngineSettingsRefused;
use App\Exceptions\HistoryRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Models\DatabaseHistory;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\SSH\SSHConnectionManager;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class StartHistory implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    public function __construct(public readonly DatabaseHistory $history)
    {
        $this->onQueue('server-tasks');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [KeepHistory::turn($this->history)->releaseAfter(10)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(SSHConnectionManager $connections, DatabaseHistories $histories): void
    {
        $server = $this->history->server;

        try {
            $histories->begin($connections->for($server), $this->history);
            app(DatabaseReplicas::class)->historyChanged($server, $this->history->type, true);
            activity()->performedOn($server)->withProperties(['engine' => $this->history->engine()])->log('history_turned_on');
        } catch (EngineBusy) {
            $this->refuse("A backup or a restore is running on {$server->name}, so nothing changed. Try again once it's done.");
        } catch (HistoryRefused | EngineSettingsRefused $refused) {
            $this->refuse($refused->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->refuse("Coresmith couldn't turn this on. " . SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)));
        } finally {
            $connections->disconnect($server);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->refuse('Turning this on stopped before it finished. Try again.');
    }

    private function refuse(string $why): void
    {
        $this->history->forceFill(['state' => DatabaseHistory::FAILED, 'error' => Str::limit($why, 497)])->save();
    }
}

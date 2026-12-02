<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ApplicationMove;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseManager;
use App\Services\Deployment\ApplicationDetacher;
use App\Services\Deployment\RemovedApplicationFolders;
use App\Services\Moves\Servers\AppMoves;
use App\Services\Moves\Servers\CaddyCertificates;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class ClearMovedApplication implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly ApplicationMove $move, public readonly string $side)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, ApplicationDetacher $detacher, DatabaseManager $databases, CaddyCertificates $certificates): void
    {
        $move = $this->move->fresh();
        $copy = $move === null ? null : MoveSnapshot::side($move, $this->side);
        $server = $copy?->server;

        if ($move === null || $copy === null || $server === null || ($this->side === MoveSnapshot::FROM && $move->state !== ApplicationMove::CUT_OVER && $move->application?->trashed() !== true)) {
            return;
        }

        $lock = Cache::lock('app-move-clear:' . $move->getKey(), $this->timeout + 30);

        if (!$lock->get()) {
            return;
        }

        $notes = (array) $move->notes;

        try {
            $connection = $connections->for($server);
            $detacher->detach($connection, $copy, record: false);
            $connection->execute(RemovedApplicationFolders::command($copy), sudo: true)->throw();
            rescue(fn(): array => $certificates->forget($connection, $copy->allDomains()), [], report: true);

            if ($this->side === MoveSnapshot::TO) {
                $this->dropCopies($databases, $connection, (array) ($notes['created'] ?? []));
                unset($notes['created']);
            }

            unset($notes['clear'], $notes['clear_tried_at']);
            $cleared = true;
        } catch (Throwable $e) {
            report($e);
            $cleared = false;
            $notes['clear'] = $this->side;
            $notes['clear_tried_at'] = now()->toIso8601String();
        } finally {
            $connections->disconnect($server);
            $lock->release();
        }

        $since = $move->cut_over_at ?? $move->finished_at ?? $move->created_at;
        $gaveUp = !$cleared && $since?->lte(now()->subDays(AppMoves::GIVE_UP_DAYS)) === true;

        if ($gaveUp) {
            unset($notes['clear'], $notes['clear_tried_at']);
            $notes['left'] = "{$server->name} never answered, so its copy of {$copy->name} is still there. Remove it from {$server->name} when it's back.";
        }

        $finishes = $this->side === MoveSnapshot::FROM && $move->state === ApplicationMove::CUT_OVER && ($cleared || $gaveUp);
        $move->forceFill([
            'notes' => $notes === [] ? null : $notes,
            ...($finishes ? ['state' => ApplicationMove::FINISHED, 'finished_at' => now()] : []),
        ])->save();

        if ($finishes && $move->application !== null) {
            activity()->performedOn($move->application)->withProperties(['from' => $server->name, 'left' => $gaveUp])->log('application_move_finished');
            AppMoves::ping($move->application);
        }
    }

    /**
     * @param  list<mixed>  $created
     */
    private function dropCopies(DatabaseManager $databases, SSHConnection $connection, array $created): void
    {
        foreach ($created as $pair) {
            $copy = is_array($pair) ? ManagedDatabase::query()->find($pair['copy'] ?? null) : null;

            if ($copy === null || $copy->server_id !== $this->move->to_server_id || $copy->applications()->exists()) {
                continue;
            }

            rescue(function () use ($databases, $connection, $copy): void {
                $databases->drop($connection, $copy);
                $copy->delete();
            }, report: true);
        }
    }
}

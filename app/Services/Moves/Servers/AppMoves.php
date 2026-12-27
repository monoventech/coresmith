<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Enums\CancelOutcome;
use App\Enums\PowerState;
use App\Events\FleetChanged;
use App\Exceptions\MoveRefused;
use App\Jobs\CheckDomainReach;
use App\Jobs\ClearMovedApplication;
use App\Jobs\CopyMovedData;
use App\Jobs\MoveApplication;
use App\Jobs\QuietMovedApplication;
use App\Jobs\RefreshEncoreCallers;
use App\Jobs\StartApplication;
use App\Jobs\SyncApplicationAddresses;
use App\Jobs\SyncApplicationRoute;
use App\Jobs\SyncServerFrontDoor;
use App\Jobs\SyncServerTunnel;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerFrontDoor;
use App\Models\ServerTunnel;
use App\Models\User;
use App\Services\Database\DatabaseConnections;
use App\Services\Deployment\DeploymentCancellation;
use App\Services\Server\PortAllocator;
use App\Services\SlugGenerator;
use App\Stacks\GoFrameworks;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final readonly class AppMoves
{
    public const LOCK_SECONDS = 30;

    public const SETTLE_HOURS = 24;

    public const GIVE_UP_DAYS = 7;

    public function __construct(
        private MoveTargets $targets,
        private MoveCheck $check,
        private PortAllocator $ports,
        private SlugGenerator $slugs,
        private MoveDns $dns,
        private DeploymentCancellation $cancellation,
    ) {}

    public static function lock(Application $application): string
    {
        return 'app-move:' . $application->getKey();
    }

    public function start(Application $application, Server $to, User $user): ApplicationMove
    {
        return Cache::lock(self::lock($application), self::LOCK_SECONDS)->block(10, function () use ($application, $to, $user): ApplicationMove {
            $application->refresh();
            $from = $application->server;
            $refusal = $this->targets->refusal($application);
            $target = collect($this->targets->for($user, $application))->firstWhere('id', (string) $to->getKey());

            if ($refusal !== null || $from === null) {
                throw new MoveRefused($refusal ?? "{$application->name} isn't on a server Coresmith can move it from.");
            }

            if (!is_array($target) || !$target['usable']) {
                throw new MoveRefused(is_array($target) ? (string) $target['reason'] : "{$application->name} can't move to {$to->name}.");
            }

            $check = $this->check->read($application);
            $unmanaged = MoveData::refusal($application, $from, $check);

            if ($unmanaged !== null) {
                throw new MoveRefused($unmanaged);
            }

            $deployed = $application->current_release !== null;
            $steps = MoveData::steps($check);
            $state = match (true) {
                $steps !== [] => ApplicationMove::COPYING,
                !$deployed => ApplicationMove::FINISHED,
                default => ApplicationMove::DEPLOYING,
            };
            $snapshot = MoveSnapshot::take($application);
            $notes = array_filter(['check' => $check->away ? $check->error : null, 'steps' => $state === ApplicationMove::COPYING ? $steps : null], fn(mixed $note): bool => $note !== null);

            try {
                $move = $this->ports->lock($to)->block(PortAllocator::LOCK_SECONDS, fn(): ApplicationMove => DB::transaction(function () use ($application, $from, $to, $user, $state, $snapshot, $notes): ApplicationMove {
                    $this->switch($application, $to);

                    return ApplicationMove::create([
                        'application_id' => $application->getKey(),
                        'team_id' => $application->team_id,
                        'from_server_id' => $from->getKey(),
                        'to_server_id' => $to->getKey(),
                        'user_id' => $user->getKey(),
                        'state' => $state,
                        'snapshot' => $snapshot,
                        'notes' => $notes === [] ? null : $notes,
                        'cut_over_at' => $state === ApplicationMove::FINISHED ? now() : null,
                        'finished_at' => $state === ApplicationMove::FINISHED ? now() : null,
                    ]);
                }));
            } catch (LockTimeoutException) {
                throw new MoveRefused(PortAllocator::busy($to));
            }

            $deployed = $state !== ApplicationMove::FINISHED;
            app(DatabaseConnections::class)->follow($application, $from, link: !$deployed);

            activity()->performedOn($application)->causedBy($user)->withProperties(['from' => $from->name, 'to' => $to->name])->log($deployed ? 'application_moving' : 'application_moved');

            if ($deployed) {
                MoveApplication::dispatch($move);
            } else {
                self::resync($from, $to);
            }

            self::ping($application);

            return $move;
        });
    }

    public function cutOver(ApplicationMove $move): void
    {
        $move = $move->fresh();
        $application = $move?->application;

        if ($move === null || $move->state !== ApplicationMove::DEPLOYING || $application === null) {
            return;
        }

        $move->forceFill(['state' => ApplicationMove::CUT_OVER, 'cut_over_at' => now()])->save();
        $application->unsetRelation('activeMove');
        $hosts = $this->dns->cutOver($move);
        $move->forceFill(['notes' => [...(array) $move->notes, 'dns' => $hosts]])->save();

        QuietMovedApplication::dispatch($move);

        if ($application->framework === GoFrameworks::ENCORE) {
            RefreshEncoreCallers::dispatch($application);
        }

        $chain = array_values(array_filter([
            self::tunnelSync($move->fromServer),
            self::doorSync($move->fromServer),
            self::tunnelSync($move->toServer),
            self::doorSync($move->toServer),
        ]));

        if ($chain !== []) {
            Bus::chain($chain)->dispatch();
        }

        if ($application->tailnet || $application->preview) {
            SyncApplicationAddresses::dispatch($application);
        }

        CheckDomainReach::dispatch($application)->delay(now()->addSeconds(30));
        activity()->performedOn($application)->withProperties(['from' => $move->fromServer?->name, 'to' => $move->toServer?->name])->log('application_moved');
        self::ping($application);
    }

    public function revert(ApplicationMove $move, string $state, ?string $failure = null): void
    {
        $move = $move->fresh();
        $application = $move?->application;

        if ($move === null || !$move->deploying()) {
            return;
        }

        $notes = (array) $move->notes;

        if ($application !== null && !$application->trashed() && $application->server_id === $move->to_server_id) {
            $notes[MoveSnapshot::TO] = MoveSnapshot::take($application);
            $application->forceFill(MoveSnapshot::switched((array) $move->snapshot))->save();
            $this->relink($application, (array) ($notes['created'] ?? []));
            app(DatabaseConnections::class)->follow($application);

            if (($notes['paused'] ?? false) && $move->was('current_release') !== null && $application->power_state !== PowerState::Stopped) {
                StartApplication::dispatch($application);
                SyncApplicationRoute::dispatch($application);
            }
        }

        $move->forceFill(['state' => $state, 'failure' => $failure, 'finished_at' => now(), 'notes' => $notes])->save();

        if (isset($notes[MoveSnapshot::TO])) {
            ClearMovedApplication::dispatch($move, MoveSnapshot::TO);
        }

        if ($application !== null) {
            activity()->performedOn($application)->withProperties(['from' => $move->fromServer?->name, 'to' => $move->toServer?->name, 'reason' => $failure])->log($state === ApplicationMove::FAILED ? 'application_move_failed' : 'application_move_cancelled');
            self::ping($application);
        }
    }

    public function cancel(ApplicationMove $move, User $user): ?string
    {
        $name = $move->application?->name;

        if ($move->state === ApplicationMove::CUT_OVER) {
            return "Visitors already go to {$move->toServer?->name}. Move {$name} back instead.";
        }

        if (!$move->deploying()) {
            return 'This move has already ended.';
        }

        if ($move->copying()) {
            $lock = Cache::lock(CopyMovedData::lock($move), 10);

            if (!$lock->get()) {
                $move->forceFill(['notes' => [...(array) $move->notes, 'cancel' => true]])->save();

                return null;
            }

            try {
                app(MoveData::class)->clean($move);
                $this->revert($move, ApplicationMove::CANCELLED);
            } finally {
                $lock->release();
            }

            return null;
        }

        $deployment = $move->deployment;

        if ($deployment !== null) {
            $outcome = $this->cancellation->request($deployment, $user);

            if ($outcome === CancelOutcome::TooLate || $outcome === CancelOutcome::Blueprint) {
                return "The deploy on {$move->toServer?->name} has started changing things, so the move can't be cancelled now. Let it finish, then move {$name} back if you need to.";
            }

            if ($outcome === CancelOutcome::Finished) {
                return "The deploy on {$move->toServer?->name} has already finished, so there's nothing left to cancel.";
            }

            if ($outcome !== CancelOutcome::Cancelled) {
                return null;
            }
        }

        $this->revert($move, ApplicationMove::CANCELLED);

        return null;
    }

    public function copied(ApplicationMove $move): void
    {
        $application = $move->application;

        if ($move->was('current_release') !== null) {
            $move->forceFill(['state' => ApplicationMove::DEPLOYING])->save();
            MoveApplication::dispatch($move);
        } else {
            $move->forceFill(['state' => ApplicationMove::FINISHED, 'cut_over_at' => now(), 'finished_at' => now()])->save();
            self::resync($move->fromServer, $move->toServer);

            if ($application !== null) {
                activity()->performedOn($application)->withProperties(['from' => $move->fromServer?->name, 'to' => $move->toServer?->name])->log('application_moved');
            }
        }

        if ($application !== null) {
            self::ping($application);
        }
    }

    public function finish(ApplicationMove $move): void
    {
        if ($move->state !== ApplicationMove::CUT_OVER) {
            return;
        }

        $move->forceFill(['notes' => [...(array) $move->notes, 'clear_tried_at' => now()->toIso8601String()]])->save();
        ClearMovedApplication::dispatch($move, MoveSnapshot::FROM);
    }

    public function settled(ApplicationMove $move): bool
    {
        $application = $move->application;
        $cutOver = $move->cut_over_at;

        if ($application === null || $cutOver === null) {
            return false;
        }

        if ($cutOver->lte(now()->subHours(self::SETTLE_HOURS))) {
            return true;
        }

        $reach = (array) $application->domain_reach;

        foreach ($application->allDomains() as $domain) {
            $reading = $reach[$domain] ?? null;

            if (!is_array($reading) || ($reading['ready'] ?? false) !== true || !is_string($reading['checked_at'] ?? null) || $cutOver->gt($reading['checked_at'])) {
                return false;
            }
        }

        return true;
    }

    public static function resync(?Server ...$servers): void
    {
        foreach ($servers as $server) {
            if ($server !== null) {
                SyncServerTunnel::whenCarrying($server);
                SyncServerFrontDoor::whenOpen($server);
            }
        }
    }

    /**
     * @param  list<mixed>  $created
     */
    private function relink(Application $application, array $created): void
    {
        $links = app(DatabaseConnections::class);

        foreach ($created as $pair) {
            $copy = is_array($pair) ? ManagedDatabase::query()->find($pair['copy'] ?? null) : null;
            $source = is_array($pair) ? ManagedDatabase::query()->find($pair['source'] ?? null) : null;

            if ($copy !== null) {
                $links->disconnect($application, $copy);
            }

            if ($source !== null) {
                $links->connect($application, $source);
            }
        }
    }

    public static function ping(Application $application): void
    {
        rescue(fn() => FleetChanged::forApplication($application), report: false);
    }

    private static function tunnelSync(?Server $server): ?SyncServerTunnel
    {
        return $server !== null && $server->tunnel()->where('state', ServerTunnel::OPEN)->exists() ? new SyncServerTunnel($server) : null;
    }

    private static function doorSync(?Server $server): ?SyncServerFrontDoor
    {
        return $server !== null && $server->frontDoor()->where('state', ServerFrontDoor::OPEN)->exists() ? new SyncServerFrontDoor($server) : null;
    }

    private function switch(Application $application, Server $to): void
    {
        $slug = $this->slugs->fromName($application->slug, $to);

        $application->forceFill([
            ...array_fill_keys(MoveSnapshot::SWITCHED, null),
            'server_id' => $to->getKey(),
            'slug' => $slug,
            'system_user' => $this->slugs->systemUser($slug),
            'base_port' => $this->ports->allocate($to),
            'ssr_port' => $application->ssr_port === null ? null : $this->ports->allocateSsrPort($to),
            'failed_checks' => 0,
        ])->save();
    }
}

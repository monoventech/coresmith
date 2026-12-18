<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Enums\DatabaseType;
use App\Enums\PlanFeature;
use App\Exceptions\EngineBusy;
use App\Exceptions\EngineSettingsRefused;
use App\Exceptions\ReplicaRefused;
use App\Jobs\StartReplica;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseReplica;
use App\Models\Server;
use App\Models\User;
use App\Notifications\Preferences;
use App\Notifications\ReplicaNotification;
use App\Notifications\TeamNotifier;
use App\Services\Billing\TeamBilling;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineSettings;
use App\Services\Database\EngineTuner;
use App\Services\Database\EngineUpgraders;
use App\Services\Links\LinkAddresses;
use App\Services\Links\ServerLinks;
use App\Services\Panel\Formats;
use App\Services\Server\ServerMemory;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class DatabaseReplicas
{
    public const TROUBLE_MINUTES = 5;

    public const COPY_AGAIN_MINUTES = 15;

    public const TRY_AGAIN_MINUTES = 60;

    public const RETURN_MINUTES = 10;

    public const FRESH_HOURS = 6;

    public const LINK_SECONDS = 600;

    public const SPARE_BYTES = 1024 ** 3;

    public const PASSWORD_LENGTH = 32;

    private const ERROR_LENGTH = 497;

    public function __construct(
        private ReplicaEngines $engines,
        private ReplicaReach $reach,
        private ReplicaSwitch $switch,
        private EngineUpgraders $versions,
        private ServerLinks $links,
        private TeamBilling $billing,
        private TeamNotifier $notifier,
        private SSHConnectionManager $connections,
        private EngineTuner $tuner,
    ) {}

    public function planNote(?Server $server): ?string
    {
        return $server?->team === null || $this->billing->status($server->team)->allows(PlanFeature::Replicas) ? null : PlanFeature::Replicas->note();
    }

    public function start(DatabaseReplica $replica, bool $aside = false): void
    {
        [$server, $other] = [$replica->server, $replica->replicaServer];
        ReplicaTurn::hold($replica, self::LINK_SECONDS);

        foreach ([[$server, $other], [$other, $server]] as [$databases, $apps]) {
            $refused = $this->links->join($this->links->between($databases, $apps));
            $refused === null || throw new ReplicaRefused($refused);
        }

        $this->forgetOld($replica);
        $engine = $this->engines->for($replica->type);
        [$live, $there] = [$this->connections->for($server), $this->connections->for($other)];
        $facts = $engine->facts($live);
        $tight = $this->compare($replica, $facts, $engine->facts($there), $aside);

        $password = $replica->password ?? $this->passwordOn($replica) ?? Str::password(self::PASSWORD_LENGTH, symbols: false);
        $replica->forceFill(['password' => $password, 'major' => $facts->major, 'bytes' => $facts->bytes, 'copied' => 0])->save();

        $engine->allow($live, $facts, $password, $word = Str::random(self::PASSWORD_LENGTH));
        ReplicaTurn::hold($replica, ReplicaEngine::INSTALL_SECONDS + ReplicaTurn::SECONDS);
        $engine->prepare($there, $facts, clear: !$aside);
        ReplicaTurn::hold($replica);
        $engine->watch($live, (int) $facts->major, LinkAddresses::of($other));
        $engine->watch($there, (int) $facts->major, LinkAddresses::of($server));
        $engine->keepHistoryReady($there, DatabaseHistory::of($server, $replica->type)?->state === DatabaseHistory::ON, fresh: true);
        $engine->copy($there, $facts, LinkAddresses::of($server), ServerMemory::mb($other), $password, $word, $aside, $tight);

        $replica->forceFill(['state' => DatabaseReplica::COPYING, 'error' => null, 'trouble_since' => null, 'checked_at' => now()])->save();
    }

    public function historyChanged(Server $server, DatabaseType $type, bool $on): void
    {
        $replicas = DatabaseReplica::query()->where('server_id', $server->getKey())->where('type', $type)->where('state', '!=', DatabaseReplica::LEFT)->whereNotNull('major')->with('replicaServer')->get();

        foreach ($replicas as $replica) {
            $there = $replica->replicaServer;

            if ($there !== null) {
                rescue(fn() => $this->engines->for($type)->keepHistoryReady($this->connections->for($there), $on, (int) $replica->major, fresh: true));
                $this->connections->disconnect($there);
            }
        }
    }

    public function refused(DatabaseReplica $replica, string $why, ?string $from): void
    {
        if ($replica->refresh()->state !== DatabaseReplica::STARTING) {
            return;
        }

        $replica->forceFill(['state' => $from ?? DatabaseReplica::FAILED, 'error' => Str::limit($why, self::ERROR_LENGTH), 'trouble_since' => $from === null ? null : $replica->trouble_since ?? now()])->save();
        $from === null || $from === DatabaseReplica::FOLLOWING || $this->tellOnce($replica, ReplicaNotification::FAILED);
    }

    public function keep(DatabaseReplica $replica): void
    {
        if ($replica->server === null || DatabaseEngine::changingOn($replica->server, $replica->type) !== null) {
            return;
        }

        match ($replica->state) {
            DatabaseReplica::COPYING => $this->followCopy($replica, $this->reach->live($replica)),
            DatabaseReplica::FOLLOWING => $this->judge($replica, $this->reach->live($replica)),
            DatabaseReplica::RETURNING => $this->bringBack($replica),
            DatabaseReplica::FAILED => $this->tryAgain($replica),
            DatabaseReplica::STARTING, DatabaseReplica::STOPPING => $this->giveUp($replica),
            default => null,
        };

        if ($replica->state === DatabaseReplica::FOLLOWING) {
            $this->forgetOld($replica);
            $this->sweep($replica);
        }
    }

    /**
     * @param  callable(): void  $change
     */
    public function fit(Server $server, DatabaseEngine $engine, EngineSettings $settings, callable $change): void
    {
        $replica = DatabaseReplica::of($server, $engine->type);

        if ($replica?->state !== DatabaseReplica::FOLLOWING || $replica->replicaServer === null) {
            $change();

            return;
        }

        $other = $replica->replicaServer;
        $memory = ServerMemory::mb($other);
        $follow = fn() => $this->tuner->apply($this->connections->for($other), $engine->type, new EngineSettings(EngineSettings::suggested($engine->type, $memory)->memoryMb, $settings->connections), $memory);

        if ($settings->connections <= (int) $engine->max_connections) {
            $change();
            rescue($follow);

            return;
        }

        try {
            $follow();
        } catch (EngineSettingsRefused | EngineBusy $refused) {
            throw $refused;
        } catch (RuntimeException) {
            throw new EngineSettingsRefused("The replica on {$other->name} has to take the new number of connections first, and Coresmith can't reach it. Nothing changed.");
        }

        $change();
    }

    public function bringExtensions(?Server $server, DatabaseType $type): void
    {
        $replica = DatabaseReplica::of($server, $type);

        if ($replica?->state === DatabaseReplica::FOLLOWING) {
            $engine = $this->engines->for($type);
            $engine->prepare($this->connections->for($replica->replicaServer), $engine->facts($this->connections->for($replica->server)), clear: false);
        }
    }

    public function makeAgain(?Server $server, DatabaseType $type): void
    {
        $replica = DatabaseReplica::of($server, $type);

        if ($replica !== null && in_array($replica->state, [DatabaseReplica::COPYING, DatabaseReplica::FOLLOWING, DatabaseReplica::FAILED], true)) {
            $this->copyAgain($replica);
        }
    }

    public function letGo(?Server ...$servers): void
    {
        array_map($this->connections->disconnect(...), array_filter($servers));
    }

    public function switched(DatabaseReplica $replica): void
    {
        $this->finished($replica, null);
        activity()->performedOn($replica->server)->causedBy($this->by($replica))->withProperties(['engine' => $replica->engine(), 'from' => $replica->replicaServer?->name, 'to' => $replica->server?->name])->log('replica_switched');
        $this->tell($replica, ReplicaNotification::SWITCHED);
    }

    public function notSwitched(DatabaseReplica $replica, string $why): void
    {
        $replica->state === DatabaseReplica::SWITCHING && $replica->forceFill(['state' => DatabaseReplica::FOLLOWING])->save();
        $this->finished($replica, Str::limit($why, self::ERROR_LENGTH));
        activity()->performedOn($replica->server)->causedBy($this->by($replica))->withProperties(['engine' => $replica->engine(), 'on' => $replica->replicaServer?->name, 'error' => $why])->log('replica_not_switched');
        $this->tell($replica, ReplicaNotification::NOT_SWITCHED, $why);
    }

    public function notRemoved(DatabaseReplica $replica, string $before, string $why): void
    {
        $replica->forceFill(['state' => $before, 'error' => Str::limit($why, self::ERROR_LENGTH)])->save();
        activity()->performedOn($replica->server)->withProperties(['engine' => $replica->engine(), 'on' => $replica->replicaServer?->name, 'error' => $why])->log('replica_not_removed');
    }

    private function finished(DatabaseReplica $replica, ?string $error): void
    {
        $replica->forceFill(['switch' => [...(array) $replica->switch, 'step' => null, 'error' => $error, 'finished_at' => now()->toIso8601String()]])->save();
        $replica->load(['server', 'replicaServer']);
    }

    private function by(DatabaseReplica $replica): ?User
    {
        return User::query()->find(((array) $replica->switch)['by'] ?? null);
    }

    private function tell(DatabaseReplica $replica, string $what, ?string $error = null): void
    {
        rescue(fn() => $this->notifier->send($replica->server?->team, Preferences::SERVER_ALERTS, new ReplicaNotification($replica, $what, $error), about: $replica->server));
    }

    private function tellOnce(DatabaseReplica $replica, string $what): void
    {
        if ($replica->told_at === null) {
            $replica->forceFill(['told_at' => now()])->save();
            activity()->performedOn($replica->server)->withProperties(['engine' => $replica->engine(), 'on' => $replica->replicaServer?->name, 'error' => $replica->error])->log($what === ReplicaNotification::FAILED ? 'replica_failed' : 'replica_stopped');
            $this->tell($replica, $what, $replica->error);
        }
    }

    private function passwordOn(DatabaseReplica $replica): ?string
    {
        return DatabaseReplica::query()->where('server_id', $replica->server_id)->where('type', $replica->type)->whereKeyNot($replica->getKey())->whereNotNull('password')->first()?->password;
    }

    private function forgetOld(DatabaseReplica $replica): void
    {
        $old = ((array) $replica->switch)['old'] ?? null;

        if (is_int($old)) {
            rescue(fn() => $this->versions->for($replica->type)->forget($this->connections->for($replica->replicaServer), $old));
            $replica->forceFill(['switch' => [...(array) $replica->switch, 'old' => null]])->save();
        }
    }

    private function sweep(DatabaseReplica $replica): void
    {
        if (Cache::add("database-replica-swept:{$replica->getKey()}", true, now()->addDay())) {
            array_map(fn(Server $server) => rescue(fn() => $this->engines->for($replica->type)->sweep($this->connections->for($server), (int) $replica->major)), array_filter([$replica->server, $replica->replicaServer]));
        }
    }

    private function compare(DatabaseReplica $replica, EngineFacts $facts, EngineFacts $there, bool $aside): bool
    {
        [$server, $other, $engine] = [$replica->server, $replica->replicaServer, $replica->engine()];
        $need = (int) ($facts->bytes * 1.2) + self::SPARE_BYTES;
        $room = $there->roomWithin(DatabaseManager::DISK_LIMIT_PERCENT);
        $tight = !$aside && $room < $need && $room + $there->copy >= $need;

        $refused = match (true) {
            $facts->major === null => "{$engine} on {$server->name} didn't answer. Check it's running, then try again.",
            $facts->follows => "{$engine} on {$server->name} is a replica itself, so it can't have one.",
            ($kept = $this->engines->for($replica->type)->refusal($facts, (string) $server->name, $engine)) !== null => $kept,
            $facts->processor !== $there->processor => "{$server->name} and {$other->name} have different kinds of processors ({$facts->processor} and {$there->processor}). A replica needs the same kind.",
            $facts->library !== $there->library => "{$server->name} and {$other->name} run different versions of their system, and text would be sorted differently on each. Pick a server with the same system.",
            $room < $need && !$tight => 'The replica needs ' . Formats::bytes($need) . " free on {$other->name}, and " . Formats::bytes($room) . ' is free below the ' . DatabaseManager::DISK_LIMIT_PERCENT . '% where Coresmith stops.'
                . ($aside ? " Remove the replica, which also deletes the data {$other->name} had before the switch, then add it again." : ''),
            default => null,
        };

        $refused === null || throw new ReplicaRefused($refused);

        return $tight;
    }

    private function bringBack(DatabaseReplica $replica): void
    {
        if ($this->reach->copy($replica) !== null && Cache::add("database-replica-returns:{$replica->getKey()}:{$replica->switched_at?->getTimestamp()}", true, now()->addMinutes(self::RETURN_MINUTES))) {
            $this->copyAgain($replica, aside: true);
        }
    }

    private function tryAgain(DatabaseReplica $replica): void
    {
        $due = $replica->copied_at !== null && $replica->updated_at?->lt(now()->subMinutes(self::TRY_AGAIN_MINUTES)) === true;

        if ($due && $this->reach->live($replica)?->live === true && $this->reach->copy($replica) !== null) {
            $this->copyAgain($replica, aside: $replica->leftBehind());
        }
    }

    private function giveUp(DatabaseReplica $replica): void
    {
        $replica->busy() || $replica->forceFill(match (true) {
            $replica->state === DatabaseReplica::STOPPING => ['state' => DatabaseReplica::FAILED, 'error' => 'Removing the replica stopped before it finished. Remove it again.'],
            $replica->leftBehind() => ['state' => DatabaseReplica::RETURNING],
            $replica->copied_at !== null => ['state' => DatabaseReplica::FOLLOWING],
            default => ['state' => DatabaseReplica::FAILED, 'error' => 'Making the replica stopped before it finished. Try again.'],
        })->save();
    }

    private function followCopy(DatabaseReplica $replica, ?ReplicaReading $reading): void
    {
        $copy = $this->reach->copy($replica);

        if ($copy === null) {
            return;
        }

        if ($copy->copying) {
            $replica->forceFill(['copied' => $reading->copied ?? $copy->copied ?? $replica->copied, 'bytes' => max((int) $replica->bytes, (int) ($reading->total ?? $copy->total)), 'checked_at' => now()])->save();

            return;
        }

        if (!$copy->done) {
            $this->copyBroke($replica, $copy);

            return;
        }

        $replica->forceFill(['state' => DatabaseReplica::FOLLOWING, 'error' => null, 'copied_at' => now(), 'copied' => null, 'trouble_since' => null])->save();
        activity()->performedOn($replica->server)->withProperties(['engine' => $replica->engine(), 'on' => $replica->replicaServer?->name])->log('replica_made');
        $this->judge($replica, $this->reach->live($replica));
    }

    private function copyBroke(DatabaseReplica $replica, CopyReading $copy): void
    {
        $said = $copy->failed ?? '';
        $replica->forceFill([
            'state' => match (true) {
                $copy->kept => DatabaseReplica::FOLLOWING,
                $replica->leftBehind() => DatabaseReplica::RETURNING,
                default => DatabaseReplica::FAILED,
            },
            'error' => Str::limit("Coresmith couldn't copy {$replica->engine()} to {$replica->replicaServer?->name}." . ($said === '' ? ' The copy stopped before it finished.' : " It said: {$said}"), self::ERROR_LENGTH),
            'trouble_since' => $copy->kept ? now() : null,
            'checked_at' => now(),
        ])->save();
        $this->tellOnce($replica, ReplicaNotification::FAILED);
    }

    private function judge(DatabaseReplica $replica, ?ReplicaReading $reading): void
    {
        if ($reading?->live !== true) {
            $last = $this->reach->copy($replica)?->lastChange;
            $replica->forceFill(['checked_at' => now(), ...($last === null ? [] : ['current_until' => $last])])->save();

            if ($reading !== null && (((array) $replica->switch)['stopped'] ?? false) === true) {
                rescue(fn() => $this->switch->startAgain($replica), report: false);
            }

            return;
        }

        if ($reading->follows) {
            $this->follows($replica, $reading);

            return;
        }

        $copy = $this->reach->copy($replica);
        $alone = $copy?->runs === true && !$copy->replica;

        if ($reading->lost && !$alone) {
            $this->copyAgain($replica);

            return;
        }

        $copy === null || $copy->runs || rescue(fn() => $this->engines->for($replica->type)->startAgain($this->connections->for($replica->replicaServer), (int) $replica->major), report: false);
        $since = $replica->trouble_since;
        $replica->forceFill([
            'trouble_since' => $since ?? now(),
            'checked_at' => now(),
            'error' => $since === null ? null : Str::limit($this->trouble($replica, $copy, $alone), self::ERROR_LENGTH),
        ])->save();

        if ($since?->lt(now()->subMinutes(self::TROUBLE_MINUTES)) === true) {
            $this->tellOnce($replica, ReplicaNotification::STOPPED);
        }

        if ($copy !== null && !$alone && $this->copyMayHelp($replica, $since)) {
            $this->copyAgain($replica);
        }
    }

    private function trouble(DatabaseReplica $replica, ?CopyReading $copy, bool $alone): string
    {
        $other = $replica->replicaServer?->name;

        return match (true) {
            $copy === null => "Coresmith can't reach {$other}, so the replica may be behind.",
            $alone => "Someone made {$replica->engine()} on {$other} live by hand, so it stopped following. Remove the replica, then add it again.",
            $copy->said !== null => "The replica on {$other} stopped following. It said: {$copy->said}",
            default => "The replica on {$other} stopped following.",
        };
    }

    private function copyMayHelp(DatabaseReplica $replica, ?\DateTimeInterface $since): bool
    {
        return $since !== null
            && now()->subMinutes(self::COPY_AGAIN_MINUTES)->gt($since)
            && $replica->copied_at?->gt(now()->subHours(self::FRESH_HOURS)) !== true
            && Cache::add("database-replica-again:{$replica->getKey()}", true, now()->addMinutes(self::TRY_AGAIN_MINUTES));
    }

    private function follows(DatabaseReplica $replica, ReplicaReading $reading): void
    {
        $told = $replica->told_at !== null;
        $replica->forceFill([
            'behind' => $reading->behind,
            'current_until' => now()->subMilliseconds((int) ($reading->behind === 0 ? 0 : $reading->seconds * 1000)),
            'error' => null,
            'trouble_since' => null,
            'told_at' => null,
            'checked_at' => now(),
            ...($reading->events === null ? [] : ['enabled_events' => $reading->events]),
        ])->save();

        if ($told) {
            activity()->performedOn($replica->server)->withProperties(['engine' => $replica->engine(), 'on' => $replica->replicaServer?->name])->log('replica_follows_again');
            $this->tell($replica, ReplicaNotification::FOLLOWS);
        }
    }

    private function copyAgain(DatabaseReplica $replica, bool $aside = false): void
    {
        $from = in_array($replica->state, [DatabaseReplica::FOLLOWING, DatabaseReplica::RETURNING], true) ? $replica->state : null;
        $replica->forceFill(['state' => DatabaseReplica::STARTING])->touch();
        StartReplica::dispatch($replica, $aside, $from);
    }
}

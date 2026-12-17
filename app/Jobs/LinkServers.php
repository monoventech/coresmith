<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Events\FleetChanged;
use App\Exceptions\LinkFailed;
use App\Exceptions\SSHCommandFailedException;
use App\Exceptions\UnsupportedOperatingSystemException;
use App\Models\Server;
use App\Models\ServerLink;
use App\Services\Links\LinkSync;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnectionManager;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class LinkServers implements ShouldQueue
{
    use Queueable;

    public const WAIT_SECONDS = 10;

    public const PATIENCE_SECONDS = 120;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    public function __construct(public readonly ServerLink $link)
    {
        $this->onQueue('server-tasks');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return array_map(
            fn(string $server): WithoutOverlapping => (new WithoutOverlapping("server-link:{$server}"))->releaseAfter(self::WAIT_SECONDS)->expireAfter($this->timeout),
            [$this->link->database_server_id, $this->link->app_server_id],
        );
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHour();
    }

    public function runNow(): void
    {
        $locks = collect($this->middleware())
            ->map(fn(WithoutOverlapping $turn): string => $turn->getLockKey($this))
            ->sort()
            ->map(fn(string $key): Lock => Cache::lock($key, $this->timeout));

        try {
            $locks->each(fn(Lock $lock) => $lock->block(self::PATIENCE_SECONDS));
            app()->call([$this, 'handle'], ['connections' => new SSHConnectionManager]);
        } finally {
            $locks->each(fn(Lock $lock) => $lock->release());
        }
    }

    public function handle(SSHConnectionManager $connections, LinkSync $sync, ServerLinks $links): void
    {
        $link = $this->link->fresh(['databaseServer', 'appServer']);

        if ($link === null) {
            return;
        }

        $servers = array_values(array_filter([$link->databaseServer, $link->appServer]));

        try {
            $links->wanted($link) ? $this->join($link, $connections, $sync, $links) : $this->part($link, $servers, $connections, $sync, $links);
        } finally {
            foreach ($servers as $server) {
                $connections->disconnect($server);
                FleetChanged::forServer($server);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        ServerLink::query()->whereKey($this->link->getKey())->where('state', '!=', ServerLink::LINKED)
            ->update(['state' => ServerLink::FAILED, 'error' => 'Linking the servers stopped before it finished. Try again.', 'checked_at' => now()]);
    }

    private function join(ServerLink $link, SSHConnectionManager $connections, LinkSync $sync, ServerLinks $links): void
    {
        [$databases, $apps] = [$link->databaseServer, $link->appServer];
        [$error, $ports] = [null, []];

        try {
            foreach ([$databases, $apps] as $server) {
                $sync->prepare($connections->for($server));
                $server->refresh();
            }

            foreach ([$databases, $apps] as $server) {
                $sync->apply($connections->for($server), $links->neighbours($server), $links->ports($server));
            }

            $sync->met($connections->for($apps), $databases) || throw LinkFailed::unmet($databases, $apps);

            foreach ($ports = $links->ports($databases, $apps) as $port) {
                $sync->opens($connections->for($apps), $databases, $port) || throw LinkFailed::shut($databases, $apps, $port);
            }
        } catch (LinkFailed $failed) {
            $error = $failed->getMessage();
        } catch (UnsupportedOperatingSystemException) {
            $error = 'Servers can be linked on Ubuntu, Debian, Rocky Linux, AlmaLinux, Fedora and Amazon Linux, and one of these runs something else.';
        } catch (RuntimeException $e) {
            if ($e instanceof SSHCommandFailedException) {
                report($e);
            }

            if ($link->state === ServerLink::LINKED) {
                return;
            }

            $error = "Coresmith couldn't finish linking {$apps->name} to {$databases->name}. " . SSHCommandFailedException::reason($e);
        }

        $link->forceFill([
            'state' => $error === null ? ServerLink::LINKED : ServerLink::FAILED,
            'ports' => $error === null ? $ports : $link->ports,
            'error' => $error,
            'linked_at' => $error === null ? $link->linked_at ?? now() : $link->linked_at,
            'checked_at' => now(),
        ])->save();
    }

    /**
     * @param  list<Server>  $servers
     */
    private function part(ServerLink $link, array $servers, SSHConnectionManager $connections, LinkSync $sync, ServerLinks $links): void
    {
        $cleaned = array_filter($servers, fn(Server $server): bool => rescue(function () use ($link, $server, $connections, $sync, $links): bool {
            $others = $links->neighbours($server, $link);
            $others === [] ? $sync->remove($connections->for($server)) : $sync->apply($connections->for($server), $others, $links->ports($server));

            return true;
        }, false, report: false));

        count($cleaned) === count($servers) ? $link->delete() : $link->forceFill(['state' => ServerLink::LINKING, 'error' => null, 'checked_at' => now()])->save();
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Events\FleetChanged;
use App\Exceptions\SettingsTurnedDown;
use App\Jobs\RenewApplication;
use App\Jobs\SwitchDatabase;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\LogSanitizer;
use App\Services\Links\ServerLinks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final readonly class DatabaseHandOver
{
    public const SWITCHING = 'switching';

    public const FAILED = 'failed';

    public const STALLED_MINUTES = 60;

    private const STOPPED = 'The switch stopped before it finished.';

    public function __construct(private DatabaseConnections $connections, private ServerLinks $links, private AppSettings $settings) {}

    public static function switching(Application $application): bool
    {
        return DB::table('application_database')->where('application_id', $application->getKey())->where('switching_at', '>', now()->subMinutes(self::STALLED_MINUTES))->exists();
    }

    public function source(ManagedDatabase $copy): ?ManagedDatabase
    {
        $restore = (array) $copy->restore;
        $of = ($restore['state'] ?? null) === 'done' ? ($restore['of'] ?? null) : null;

        return is_string($of) ? ManagedDatabase::withTrashed()->where('team_id', $copy->team_id)->with('server')->find($of) : null;
    }

    /**
     * @return list<array{name: string, href: string, state: string|null, error: string|null, away: string|null}>
     */
    public function present(User $user, ManagedDatabase $copy): array
    {
        return $this->apps($user, $copy)->map(fn(Application $application): array => [
            'name' => (string) $application->name,
            'href' => route('servers.applications.show', [$application->server, $application]),
            ...$this->progress($application, $copy),
            'away' => $application->server->unreachable_since === null ? null : (string) $application->server->name,
        ])->all();
    }

    public function refusal(User $user, ManagedDatabase $copy): ?string
    {
        $apps = $this->apps($user, $copy);
        $move = ApplicationMove::query()->whereIn('state', ApplicationMove::BEFORE_CUT_OVER)->whereIn('application_id', $apps->pluck('id'))->with(['application', 'toServer'])->first();

        return match (true) {
            $copy->isTestCopy() => "{$copy->name} is a test copy, so apps don't switch to it.",
            $apps->isEmpty() => null,
            $copy->server?->unreachable_since !== null => "{$copy->server->name} isn't answering, so no app can switch to {$copy->name} now.",
            $move !== null => "{$move->application?->name} is moving to {$move->toServer?->name}. Switch once it's there.",
            default => $apps->map(fn(Application $application): ?string => $this->links->refusal($user, $copy->server, $application->server))->filter()->first(),
        };
    }

    /**
     * @return array{now: list<string>, later: list<string>, away: list<string>}
     */
    public function start(User $user, ManagedDatabase $copy): array
    {
        $source = $this->source($copy);
        $names = ['now' => [], 'later' => [], 'away' => []];

        foreach ($source === null ? [] : $this->apps($user, $copy) as $application) {
            if ($this->progress($application, $copy)['state'] === self::SWITCHING) {
                continue;
            }

            if ($application->server->unreachable_since !== null) {
                $this->connections->connect($application, $copy, dead: true);
                $this->connections->disconnect($application, $source);
                $names['later'][] = (string) $application->name;
                $names['away'][] = (string) $application->server->name;

                continue;
            }

            $this->note($application, $source, ['switching_to' => $copy->getKey(), 'switching_at' => now(), 'switch_error' => null]);
            SwitchDatabase::dispatch($application, $source, $copy);
            $names['now'][] = (string) $application->name;
        }

        return [...$names, 'away' => array_values(array_unique($names['away']))];
    }

    public function switch(Application $application, ManagedDatabase $from, ManagedDatabase $to): void
    {
        $application->refresh();

        if (!$from->applications()->whereKey($application->getKey())->exists() || $application->server === null) {
            return;
        }

        $application->databases()->syncWithoutDetaching([$to->getKey()]);

        if (ServerLinks::across($application, $to)) {
            $unlinked = $this->links->join($this->links->between($to->server, $application->server));

            if ($unlinked !== null) {
                $this->connections->detach($application, $to);

                throw new RuntimeException($unlinked);
            }

            $application->refresh();
        }

        $before = (string) $application->env_variables;
        $this->connections->connect($application, $to);
        $given = (string) $application->env_variables;

        try {
            (new RenewApplication($application, array_keys($this->connections->variables($application, $to))))->runNow();
        } catch (SettingsTurnedDown $turnedDown) {
            if ($turnedDown->lost) {
                throw $turnedDown;
            }

            $application->refresh();
            $application->env_variables === $given ? $this->settings->change($application, $before) : $this->connections->write($application, $from);
            $this->connections->disconnect($application, $to);

            throw new RuntimeException($turnedDown->reason . ($turnedDown->kept ? " It uses {$from->name} again." : " It doesn't start with {$from->name} either."), previous: $turnedDown);
        }

        $this->connections->disconnect($application, $from);
        FleetChanged::forApplication($application);
    }

    public function stopped(Application $application, ManagedDatabase $from, ManagedDatabase $to, ?Throwable $exception): void
    {
        $said = $exception instanceof RuntimeException ? app(LogSanitizer::class)->sanitize($exception->getMessage(), $application) : '';
        $error = Str::limit($said === '' ? self::STOPPED : $said, 480);

        $this->note($application, $from, ['switching_at' => null, 'switch_error' => $error]);
        activity()->performedOn($application)->withProperties(['from' => $from->name, 'to' => $to->name, 'error' => $error])->log('database_not_switched');
        FleetChanged::forApplication($application);
    }

    /**
     * @return Collection<int, Application>
     */
    private function apps(User $user, ManagedDatabase $copy): Collection
    {
        return collect($copy->isTestCopy() ? [] : $this->source($copy)?->applications()->withPivot(['switching_to', 'switching_at', 'switch_error'])->whereHas('server')->with('server')->orderBy('name')->get())
            ->filter(fn(Application $application): bool => $user->can('manageEnvironment', $application))
            ->values();
    }

    /**
     * @return array{state: string|null, error: string|null}
     */
    private function progress(Application $application, ManagedDatabase $copy): array
    {
        $pivot = $application->getRelation('pivot');
        $ours = $pivot->getAttribute('switching_to') === $copy->getKey();
        $since = $ours && $pivot->getAttribute('switching_at') !== null ? CarbonImmutable::parse($pivot->getAttribute('switching_at')) : null;
        $error = $ours ? $pivot->getAttribute('switch_error') : null;

        return match (true) {
            $since?->gt(now()->subMinutes(self::STALLED_MINUTES)) === true => ['state' => self::SWITCHING, 'error' => null],
            $since !== null => ['state' => self::FAILED, 'error' => self::STOPPED],
            is_string($error) => ['state' => self::FAILED, 'error' => $error],
            default => ['state' => null, 'error' => null],
        };
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function note(Application $application, ManagedDatabase $from, array $progress): void
    {
        $from->applications()->updateExistingPivot($application->getKey(), $progress);
    }
}

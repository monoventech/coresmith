<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves;

use App\Enums\Edition;
use App\Enums\PackageSource;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\SourceProviderType;
use App\Enums\TeamRole;
use App\Jobs\LinkRepository;
use App\Jobs\TakeOverServer;
use App\Models\Application;
use App\Models\ApplicationBucket;
use App\Models\BackupDestination;
use App\Models\CloudProvider;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\DatabaseReplica;
use App\Models\DatabaseUser;
use App\Models\EncoreBroker;
use App\Models\ManagedDatabase;
use App\Models\MoveCode;
use App\Models\PackageCredential;
use App\Models\Project;
use App\Models\SavedQuery;
use App\Models\Server;
use App\Models\Service;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Billing\PlanGate;
use App\Services\Caddy\CaddyRouteBuilder;
use App\Services\Deployment\EncoreBrokers;
use App\Services\Panel\SmartToggles;
use App\Services\Projects\AppTags;
use App\Services\Teams\TeamInvitations;
use App\Services\Teams\TeamSlug;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TeamImporter
{
    private const APPLICATION_ID = '/^[0-9a-z]{26}$/D';

    public function __construct(
        private readonly TeamInvitations $invitations,
        private readonly MoveChecks $checks,
        private readonly PlanGate $plans,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{team: string, from: string, servers: list<string>, applications: int, databases: int, members: int, github: int, reconnect: array<string, int>, webhooks: int, problems: list<string>, plan: ?string}
     */
    public function preview(array $payload, ?Team $team = null, ?User $user = null): array
    {
        $types = $this->providerTypes($payload);
        $applications = collect($this->records($payload, 'applications'));
        $typeOf = fn(array $application): ?SourceProviderType => $types[(string) ($application['source_provider'] ?? '')] ?? null;

        return [
            'team' => (string) ($payload['team']['name'] ?? ''),
            'from' => (string) ($payload['from'] ?? ''),
            'servers' => array_map(fn(array $server): string => (string) ($server['name'] ?? ''), $this->records($payload, 'servers')),
            'applications' => $applications->count(),
            'databases' => count($this->records($payload, 'databases')),
            'services' => count($this->records($payload, 'services')),
            'members' => count($this->records($payload, 'members')),
            'github' => $applications->filter(fn(array $application): bool => $typeOf($application) === SourceProviderType::GitHubApp)->count(),
            'reconnect' => $applications->map($typeOf)
                ->filter(fn(?SourceProviderType $type): bool => $type === SourceProviderType::GitLab || $type === SourceProviderType::Bitbucket)
                ->countBy(fn(SourceProviderType $type): string => $type->label())
                ->all(),
            'webhooks' => count($this->records($payload, 'webhook_endpoints')),
            'problems' => $this->checks->problems($payload),
            'plan' => $team instanceof Team && $user instanceof User ? $this->plans->moveRefusal($team, $user, $this->name($payload), count($this->records($payload, 'servers')), $this->people($payload, $team, $user)) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function import(array $payload, MoveCode $code, User $owner): Team
    {
        $problems = $this->checks->problems($payload);

        if ($problems !== []) {
            $this->refuse($problems[0]);
        }

        [$team, $servers] = DB::transaction(function () use ($payload, $code, $owner): array {
            $locked = MoveCode::query()->lockForUpdate()->findOrFail($code->getKey());

            if ($locked->imported_at !== null) {
                $this->refuse('This move code has already been used. Create a new one, then download the file again from ' . MoveSide::origin() . '.');
            }

            $into = Edition::current()->isCloud() ? $this->landing($payload, $locked, $owner) : null;

            $this->ensureFits($payload, $into === null);

            return $this->create($payload, $locked, $owner, $into);
        });

        foreach ($this->records($payload, 'members') as $member) {
            $email = Str::lower(trim((string) ($member['email'] ?? '')));

            if ($email !== '' && $email !== Str::lower((string) $owner->email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && !$team->members()->where('email', $email)->exists()) {
                $this->invitations->invite($team, $email, TeamRole::tryFrom((string) ($member['role'] ?? '')) ?? TeamRole::Member, $owner, ($member['sees_everything'] ?? true) !== false);
            }
        }

        foreach ($servers as $server) {
            TakeOverServer::dispatch($server);
        }

        return $team;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: Team, 1: list<Server>}
     */
    private function create(array $payload, MoveCode $code, User $owner, ?Team $into): array
    {
        $team = $into ?? $this->newTeam($payload, $owner);

        $accounts = [];
        foreach ($this->records($payload, 'cloud_providers') as $record) {
            $account = new CloudProvider;
            $account->forceFill(['team_id' => $team->id, ...MoveColumns::pick($record, MoveColumns::CLOUD_PROVIDERS)])->save();
            $accounts[(string) $record['ref']] = $account->id;
        }

        $servers = [];
        foreach ($this->records($payload, 'servers') as $record) {
            $server = new Server;
            $known = MoveColumns::pick($record, MoveColumns::SERVERS);
            $server->forceFill([
                'team_id' => $team->id,
                'cloud_provider_id' => $accounts[(string) ($record['cloud_provider'] ?? '')] ?? null,
                'tags' => AppTags::imported(is_array($record['tags'] ?? null) ? $record['tags'] : [$record['environment'] ?? null]),
                ...$known,
                'link_address' => isset($known['link_address']) && Server::withTrashed()->where('team_id', $team->id)->where('link_address', $known['link_address'])->exists() ? null : $known['link_address'] ?? null,
                'status' => ServerStatus::Moving,
                'takeover' => ['state' => 'waiting', 'cloud_key' => (string) $record['ssh_public_key'], 'attempts' => 0, 'error' => null, 'from' => MoveSide::label($this->sender($payload))],
            ])->save();
            $servers[(string) $record['ref']] = $server;

            foreach ((array) ($record['engines'] ?? []) as $engine) {
                $upgrade = is_array($engine['upgrade'] ?? null) ? MoveColumns::pick($engine['upgrade'], MoveColumns::ENGINE_UPGRADE) : null;
                (new DatabaseEngine)->forceFill(['server_id' => $server->getKey(), ...MoveColumns::pick($engine, MoveColumns::DATABASE_ENGINES), 'upgrade' => $upgrade])->save();
            }

            $this->brokers($server, (array) ($record['encore_brokers'] ?? []));
        }

        foreach ($this->records($payload, 'replicas') as $record) {
            (new DatabaseReplica)->forceFill(['server_id' => $servers[(string) $record['server']]->getKey(), 'replica_server_id' => $servers[(string) $record['replica_server']]->getKey(), ...MoveColumns::pick($record, MoveColumns::DATABASE_REPLICAS)])->save();
        }

        $providers = [];
        $relink = [];
        foreach ($this->records($payload, 'source_providers') as $record) {
            $type = SourceProviderType::tryFrom((string) ($record['type'] ?? ''));

            if ($type === null) {
                continue;
            }

            $kept = in_array($type, LinkRepository::TYPES, true) ? SourceProvider::query()->where('team_id', $team->id)->where('type', $type->value)->first() : null;

            if ($kept !== null) {
                $providers[(string) $record['ref']] = $kept->id;
                $relink[(string) $record['ref']] = [$type->label(), $kept->connected()];

                continue;
            }

            $provider = new SourceProvider;
            $provider->forceFill(['team_id' => $team->id, 'type' => $type, ...match ($type) {
                SourceProviderType::GitHubApp => ['name' => ucfirst(MoveSide::label($this->sender($payload))), 'installation_id' => null, 'access_token' => null],
                SourceProviderType::Custom => ['name' => (string) ($record['name'] ?? 'Custom'), 'custom_host' => $record['custom_host'] ?? null, 'access_token' => null],
                default => ['name' => (string) ($record['name'] ?? $type->label()), 'access_token' => null],
            }])->save();
            $providers[(string) $record['ref']] = $provider->id;

            if (in_array($type, LinkRepository::TYPES, true)) {
                $relink[(string) $record['ref']] = [$type->label(), false];
            }
        }

        $environments = [];
        $projects = [];
        foreach ($this->records($payload, 'projects') as $record) {
            $project = new Project;
            $project->forceFill(['team_id' => $team->id, 'name' => (string) ($record['name'] ?? '') ?: 'Moved project'])->save();

            if (is_string($record['ref'] ?? null) && $record['ref'] !== '') {
                $projects[$record['ref']] = $project->id;
            }

            $older = array_values(array_filter((array) ($record['environments'] ?? []), 'is_array'));
            $untouched = count($older) === 1 && ($older[0]['name'] ?? null) === 'Production';

            foreach ($older as $environment) {
                if (is_string($environment['ref'] ?? null) && $environment['ref'] !== '') {
                    $environments[$environment['ref']] = ['project' => $project->id, 'tag' => $untouched ? null : (string) ($environment['name'] ?? '')];
                }
            }
        }

        $applications = [];
        foreach ($this->records($payload, 'applications') as $record) {
            $application = new Application;
            $application->forceFill([
                'team_id' => $team->id,
                'server_id' => $servers[(string) $record['server']]->id,
                'source_provider_id' => $providers[(string) ($record['source_provider'] ?? '')] ?? null,
                'project_id' => $projects[(string) ($record['project'] ?? '')] ?? $environments[(string) ($record['environment'] ?? '')]['project'] ?? null,
                'tags' => AppTags::imported(is_array($record['tags'] ?? null) ? $record['tags'] : [$environments[(string) ($record['environment'] ?? '')]['tag'] ?? null]),
                ...MoveColumns::pick($record, MoveColumns::APPLICATIONS),
                'former_route_id' => is_string($record['ref'] ?? null) && preg_match(self::APPLICATION_ID, $record['ref']) === 1 ? CaddyRouteBuilder::routeIdFor($record['ref']) : null,
                'repository_link_error' => isset($relink[(string) ($record['source_provider'] ?? '')]) && filled($record['repository_id'] ?? null) ? self::movedLink(...$relink[(string) $record['source_provider']]) : null,
                'idle_timeout_minutes' => ($record['sleeps_when_idle'] ?? false) === true ? SmartToggles::IDLE_MINUTES : 0,
                'last_request_at' => now(),
            ])->save();
            $applications[(string) $record['ref']] = $application->id;
        }

        foreach ($this->records($payload, 'webhook_endpoints') as $record) {
            if (isset($applications[(string) ($record['application'] ?? '')])) {
                (new WebhookEndpoint)->forceFill(['application_id' => $applications[(string) $record['application']], ...MoveColumns::pick($record, MoveColumns::WEBHOOK_ENDPOINTS)])->save();
            }
        }

        foreach ($this->records($payload, 'application_buckets') as $record) {
            if (isset($applications[(string) ($record['application'] ?? '')])) {
                (new ApplicationBucket)->forceFill(['application_id' => $applications[(string) $record['application']], ...MoveColumns::pick($record, MoveColumns::APPLICATION_BUCKETS)])->save();
            }
        }

        $databases = [];

        foreach ($this->records($payload, 'databases') as $record) {
            $database = (new ManagedDatabase)->forceFill(['team_id' => $team->id, 'server_id' => $servers[(string) $record['server']]->id, 'project_id' => $projects[(string) ($record['project'] ?? '')] ?? $environments[(string) ($record['environment'] ?? '')]['project'] ?? null, ...MoveColumns::pick($record, MoveColumns::DATABASES)]);
            $database->save();
            $databases[(string) ($record['ref'] ?? $database->id)] = [$database, is_array($record['branch'] ?? null) ? $record['branch'] : null];

            $database->applications()->attach(array_values(array_intersect_key($applications, array_flip(array_filter((array) ($record['applications'] ?? []), is_string(...))))));

            foreach ((array) ($record['users'] ?? []) as $user) {
                (new DatabaseUser)->forceFill(['database_id' => $database->getKey(), ...MoveColumns::pick($user, MoveColumns::DATABASE_USERS)])->save();
            }

            foreach ((array) ($record['queries'] ?? []) as $query) {
                (new SavedQuery)->forceFill(['database_id' => $database->getKey(), ...MoveColumns::pick($query, MoveColumns::SAVED_QUERIES)])->save();
            }

            if (is_array($record['pool'] ?? null)) {
                $pool = MoveColumns::pick($record['pool'], MoveColumns::DATABASE_POOL);
                (new DatabasePool)->forceFill(['database_id' => $database->getKey(), ...$pool, ...($pool['state'] === DatabasePool::ON ? ['switched_at' => null] : [])])->save();
            }
        }

        foreach ($databases as [$database, $branch]) {
            $of = is_array($branch) && isset($branch['of']) ? ($databases[(string) $branch['of']][0] ?? null) : null;
            $branch === null || $database->forceFill(['branch' => $of === null ? $branch : [...$branch, 'of' => (string) $of->id]])->save();
        }

        foreach ($this->records($payload, 'services') as $record) {
            (new Service)->forceFill(['team_id' => $team->id, 'server_id' => $servers[(string) $record['server']]->id, ...MoveColumns::pick($record, MoveColumns::SERVICES), 'status' => ServiceStatus::Ready])->save();
        }

        foreach ($this->records($payload, 'package_credentials') as $record) {
            if (PackageSource::tryFrom((string) ($record['source'] ?? '')) !== null && is_string($record['secret'] ?? null) && $record['secret'] !== '') {
                (new PackageCredential)->forceFill(['team_id' => $team->id, 'project_id' => $projects[(string) ($record['project'] ?? '')] ?? null, ...MoveColumns::pick($record, MoveColumns::PACKAGE_CREDENTIALS)])->save();
            }
        }

        if (is_array($payload['backup_destination'] ?? null) && !$team->backupDestination()->exists()) {
            (new BackupDestination)->forceFill(['team_id' => $team->id, ...MoveColumns::pick($payload['backup_destination'], MoveColumns::BACKUP_DESTINATION)])->save();
        }

        $code->forceFill(['imported_at' => now(), 'team_id' => $team->id, 'secret_key' => null, 'file' => null])->save();
        $owner->forceFill(['current_team_id' => $team->id])->save();

        activity()->performedOn($team)->causedBy($owner)->withProperties(['from' => $payload['from'] ?? null, 'servers' => count($servers)])->log('team_moved_in');

        return [$team, array_values($servers)];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function ensureFits(array $payload, bool $local): void
    {
        $servers = $this->records($payload, 'servers');
        $refs = array_map(fn(array $server): string => (string) ($server['ref'] ?? ''), $servers);
        $complete = $servers !== [] && collect($servers)->every(fn(array $server): bool => filled($server['ref'] ?? null) && filled($server['ip_address'] ?? null) && filled($server['ssh_private_key'] ?? null) && filled($server['ssh_public_key'] ?? null) && filled($server['host_key_fingerprint'] ?? null))
            && collect([...$this->records($payload, 'applications'), ...$this->records($payload, 'databases'), ...$this->records($payload, 'services')])->every(fn(array $record): bool => in_array((string) ($record['server'] ?? ''), $refs, true));

        if (!is_array($payload['team'] ?? null) || !$complete) {
            $this->refuse('This move file is missing parts of the team. Download it again from ' . MoveSide::origin() . '.');
        }

        $taken = $local ? Server::query()->whereIn('ip_address', array_column($servers, 'ip_address'))->value('ip_address') : null;

        if ($taken !== null) {
            $this->refuse("{$taken} is already a server here. Remove it first, then upload the file again.");
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function newTeam(array $payload, User $owner): Team
    {
        $name = $this->name($payload);
        $slug = (string) ($payload['team']['slug'] ?? '');

        $team = new Team;
        $team->forceFill(['name' => $name, 'owner_id' => $owner->getKey(), 'slug' => TeamSlug::isAvailable($slug) ? $slug : TeamSlug::generate($name)])->save();
        $team->members()->attach($owner->getKey(), ['role' => TeamRole::Owner->value]);

        return $team;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function landing(array $payload, MoveCode $code, User $owner): Team
    {
        $team = $code->team;

        if (!$team instanceof Team) {
            $this->refuse('This move code belongs to no team. Create a new one, then download the file again from ' . MoveSide::origin() . '.');
        }

        if ($team->servers()->exists()) {
            $this->refuse('This team already has servers. Remove them before you move a team in.');
        }

        $refusal = $this->plans->moveRefusal($team, $owner, $this->name($payload), count($this->records($payload, 'servers')), $this->people($payload, $team, $owner));

        if ($refusal !== null) {
            $this->refuse($refusal);
        }

        return $team;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function people(array $payload, Team $team, User $owner): int
    {
        $members = $team->members()->pluck('email')->map(fn(mixed $email): string => Str::lower((string) $email))->all();
        $invited = collect($this->records($payload, 'members'))
            ->map(fn(array $member): string => Str::lower(trim((string) ($member['email'] ?? ''))))
            ->filter(fn(string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && $email !== Str::lower((string) $owner->email) && !in_array($email, $members, true))
            ->unique();

        return count($members) + $invited->count();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function name(array $payload): string
    {
        return (string) ($payload['team']['name'] ?? '') ?: 'Moved team';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sender(array $payload): Edition
    {
        return Edition::tryFrom((string) ($payload['edition'] ?? '')) ?? Edition::Cloud;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, SourceProviderType>
     */
    private function providerTypes(array $payload): array
    {
        $types = [];

        foreach ($this->records($payload, 'source_providers') as $record) {
            $type = SourceProviderType::tryFrom((string) ($record['type'] ?? ''));

            if ($type !== null) {
                $types[(string) ($record['ref'] ?? '')] = $type;
            }
        }

        return $types;
    }

    private static function movedLink(string $label, bool $connected): string
    {
        return $connected
            ? "This app moved here from another Coresmith, so {$label} still sends its pushes there. Select Try again to send them here."
            : "This app moved here from another Coresmith, so {$label} still sends its pushes there. Connect {$label} again in Settings, Git, then select Try again.";
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function records(array $payload, string $key): array
    {
        return array_values(array_filter(is_array($payload[$key] ?? null) ? $payload[$key] : [], 'is_array'));
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    /**
     * @param  array<mixed>  $records
     */
    private function brokers(Server $server, array $records): void
    {
        $taken = [];

        foreach ($records as $record) {
            $port = is_array($record) ? $record['port'] ?? null : null;

            if (!is_int($port) || $port < EncoreBrokers::FIRST_PORT || $port > EncoreBrokers::LAST_PORT || ($port - EncoreBrokers::FIRST_PORT) % 2 !== 0 || !is_string($record['repository'] ?? null) || !is_string($record['branch'] ?? null)) {
                continue;
            }

            $scope = $record['repository'] . '#' . $record['branch'];

            if (isset($taken[$port]) || in_array($scope, $taken, true)) {
                continue;
            }

            $taken[$port] = $scope;
            EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => $record['repository'], 'branch' => $record['branch'], 'port' => $port]);
        }
    }
}

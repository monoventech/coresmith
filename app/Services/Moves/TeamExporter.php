<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves;

use App\Enums\DeploymentStatus;
use App\Enums\Edition;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Models\Application;
use App\Models\ApplicationBucket;
use App\Models\CloudProvider;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\DatabaseUser;
use App\Models\Deployment;
use App\Models\EncoreBroker;
use App\Models\ManagedDatabase;
use App\Models\PackageCredential;
use App\Models\Project;
use App\Models\SavedQuery;
use App\Models\Server;
use App\Models\Service;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Database\EngineUpgrade;
use App\Services\Runtime\AsdfManager;
use App\Services\Teams\TeamUrls;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TeamExporter
{
    public function __construct(private readonly TeamUrls $urls) {}

    /**
     * @return array<string, mixed>
     */
    public function payload(Team $team, User $owner, ?string $machineAddress = null): array
    {
        $servers = $team->servers()->orderBy('id')->get();
        $applications = $team->applications()->orderBy('id')->get();

        $this->ensureReady($servers->all(), $applications->all());

        $providers = SourceProvider::query()->whereIn('id', $applications->pluck('source_provider_id')->filter()->unique())->orderBy('id')->get();

        return [
            'id' => (string) Str::uuid(),
            'made_at' => now()->toIso8601String(),
            'from' => rtrim($this->urls->canonical(), '/'),
            'edition' => Edition::current()->value,
            'team' => ['name' => $team->name, 'slug' => $team->slug],
            'members' => $team->members()->whereKeyNot($owner->getKey())->orderBy('email')->get()
                ->map(fn(User $member): array => ['email' => $member->email, 'role' => (string) $member->pivot->role, 'sees_everything' => (bool) $member->pivot->sees_everything])->values()->all(),
            'cloud_providers' => CloudProvider::query()->where('team_id', $team->id)->orderBy('id')->get()
                ->map(fn(CloudProvider $account): array => ['ref' => $account->id, ...MoveColumns::read($account, MoveColumns::CLOUD_PROVIDERS)])->values()->all(),
            'servers' => $servers->map(fn(Server $server): array => [
                'ref' => $server->id,
                'cloud_provider' => $server->cloud_provider_id,
                'tags' => $server->tags,
                ...MoveColumns::read($server, MoveColumns::SERVERS),
                'engines' => DatabaseEngine::query()->where('server_id', $server->id)->orderBy('type')->get()->map(fn(DatabaseEngine $engine): array => $this->engine($engine))->all(),
                'encore_brokers' => EncoreBroker::query()->where('server_id', $server->id)->orderBy('port')->get()->map(fn(EncoreBroker $broker): array => MoveColumns::read($broker, MoveColumns::ENCORE_BROKERS))->all(),
                ...($server->runs_coresmith && $machineAddress !== null ? ['ip_address' => $machineAddress, 'meta' => [...(array) $server->meta, 'runtime_user' => AsdfManager::CORESMITH_HOST_USER]] : []),
            ])->values()->all(),
            'source_providers' => $providers->map(fn(SourceProvider $provider): array => [
                'ref' => $provider->id,
                'type' => $provider->type->value,
                'name' => $provider->name,
                'custom_host' => $provider->custom_host,
            ])->values()->all(),
            'projects' => $team->projects()->orderBy('id')->get()->map(fn(Project $project): array => [
                'ref' => $project->id,
                'name' => $project->name,
            ])->values()->all(),
            'applications' => $applications->map(fn(Application $application): array => [
                'ref' => $application->id,
                'server' => $application->server_id,
                'source_provider' => $application->source_provider_id,
                'project' => $application->project_id,
                'tags' => $application->tags,
                ...MoveColumns::read($application, MoveColumns::APPLICATIONS),
                'idle_timeout_minutes' => 0,
                'sleeps_when_idle' => (int) $application->idle_timeout_minutes > 0,
            ])->values()->all(),
            'webhook_endpoints' => WebhookEndpoint::query()->whereIn('application_id', $applications->pluck('id'))->orderBy('id')->get()
                ->map(fn(WebhookEndpoint $endpoint): array => ['application' => $endpoint->application_id, ...MoveColumns::read($endpoint, MoveColumns::WEBHOOK_ENDPOINTS)])->values()->all(),
            'application_buckets' => ApplicationBucket::query()->whereIn('application_id', $applications->pluck('id'))->orderBy('id')->get()
                ->map(fn(ApplicationBucket $bucket): array => ['application' => $bucket->application_id, ...MoveColumns::read($bucket, MoveColumns::APPLICATION_BUCKETS)])->values()->all(),
            'databases' => $team->databases()->with(['extraUsers', 'savedQueries', 'pool', 'applications'])->orderBy('id')->get()
                ->map(fn(ManagedDatabase $database): array => ['ref' => $database->id, 'server' => $database->server_id, 'project' => $database->project_id, ...MoveColumns::read($database, MoveColumns::DATABASES), 'branch' => $database->branch, 'applications' => $database->applications->modelKeys(), 'users' => $database->extraUsers->map(fn(DatabaseUser $user): array => MoveColumns::read($user, MoveColumns::DATABASE_USERS))->all(), 'queries' => $database->savedQueries->map(fn(SavedQuery $query): array => MoveColumns::read($query, MoveColumns::SAVED_QUERIES))->all(), 'pool' => $database->pool?->running() ? MoveColumns::read($database->pool, MoveColumns::DATABASE_POOL) : null])->values()->all(),
            'replicas' => DatabaseReplica::query()->whereIn('server_id', $servers->modelKeys())->whereIn('replica_server_id', $servers->modelKeys())->orderBy('id')->get()
                ->map(fn(DatabaseReplica $replica): array => ['server' => $replica->server_id, 'replica_server' => $replica->replica_server_id, ...MoveColumns::read($replica, MoveColumns::DATABASE_REPLICAS)])->values()->all(),
            'services' => Service::query()->where('team_id', $team->id)->where('status', ServiceStatus::Ready->value)->whereIn('server_id', $servers->modelKeys())->orderBy('id')->get()
                ->map(fn(Service $service): array => ['server' => $service->server_id, ...MoveColumns::read($service, MoveColumns::SERVICES)])->values()->all(),
            'backup_destination' => $team->backupDestination === null ? null : MoveColumns::read($team->backupDestination, MoveColumns::BACKUP_DESTINATION),
            'package_credentials' => $team->packageCredentials()->orderBy('id')->get()
                ->map(fn(PackageCredential $credential): array => ['project' => $credential->project_id, ...MoveColumns::read($credential, MoveColumns::PACKAGE_CREDENTIALS)])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function engine(DatabaseEngine $engine): array
    {
        $upgrade = (array) $engine->upgrade;

        return [
            ...MoveColumns::read($engine, MoveColumns::DATABASE_ENGINES),
            'upgrade' => ($upgrade['state'] ?? null) === EngineUpgrade::RUNNING || ($upgrade['kept'] ?? null) === null ? null : MoveColumns::pick($upgrade, MoveColumns::ENGINE_UPGRADE),
        ];
    }

    /**
     * @param  list<Server>  $servers
     * @param  list<Application>  $applications
     */
    private function ensureReady(array $servers, array $applications): void
    {
        foreach ($servers as $server) {
            if ($server->pending_host_key_fingerprint !== null) {
                $this->refuse("{$server->name}'s host key changed. Accept or reject the new key on its page, then download the move file.");
            }

            if ($server->status !== ServerStatus::Active && $server->status !== ServerStatus::Moving) {
                $this->refuse("{$server->name} isn't ready to move. Finish setting it up or remove it, then download the move file.");
            }

            $busy = CloudTask::refusal($server, 'Download the move file');

            if ($busy !== null) {
                $this->refuse($busy);
            }
        }

        $changing = Service::query()
            ->whereIn('server_id', array_map(fn(Server $server): string => $server->id, $servers))
            ->whereIn('status', [ServiceStatus::Installing->value, ServiceStatus::Removing->value])
            ->first();

        if ($changing !== null && !$changing->isStuck()) {
            $this->refuse("{$changing->name} is being " . ($changing->status === ServiceStatus::Installing ? 'set up' : 'deleted') . '. Wait for it to finish, then download the move file.');
        }

        $replica = DatabaseReplica::query()->whereIn('server_id', array_map(fn(Server $server): string => $server->id, $servers))->whereIn('state', DatabaseReplica::CHANGING)->with('server')->first();

        if ($replica !== null) {
            $this->refuse("The replica of {$replica->engine()} on {$replica->server?->name} is changing. Wait for it to finish, then download the move file.");
        }

        $deploying = Deployment::query()
            ->whereIn('application_id', array_map(fn(Application $application): string => $application->id, $applications))
            ->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Running->value])
            ->with('application')
            ->first();

        if ($deploying !== null) {
            $this->refuse("{$deploying->application?->name} is deploying. Wait for it to finish, then download the move file.");
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['code' => $message]);
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\Ability;
use App\Enums\Edition;
use App\Enums\ServerStatus;
use App\Enums\SourceProviderType;
use App\Jobs\LinkRepository;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\User;
use App\Services\Database\AppDatabaseChoice;
use App\Services\Network\ServerAddresses;
use App\Services\Runtime\Catalog;
use App\Services\Runtime\RuntimeDetector;
use App\Services\Runtime\RuntimeLifecycle;
use App\Stacks\GoFrameworks;
use App\Stacks\JavaFrameworks;
use App\Stacks\JsPresets\JsPresets;
use App\Stacks\PythonPresets\PythonPresets;
use App\Stacks\RustFrameworks;

final class AddAppForm
{
    public function __construct(private readonly Catalog $catalog, private readonly RuntimeLifecycle $lifecycle) {}

    /**
     * @return array{choices: list<array{value: string, name: string, type: string, server: string|null}>, can_create: bool, sqlite: list<string>}
     */
    public function databases(User $user, Server $server): array
    {
        return [
            'choices' => app(AppDatabaseChoice::class)->offered($server, $user),
            'can_create' => $server->status === ServerStatus::Active && $user->hasTeamAbility($server->team, Ability::CreateDatabase),
            'sqlite' => AppDatabaseChoice::SQLITE_FRAMEWORKS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function props(User $user, Server $server): array
    {
        return [
            'server' => ['id' => $server->id, 'name' => $server->name, 'href' => route('servers.show', $server), 'dns_targets' => ServerAddresses::targetsFor($server), 'network' => app(ServerNetworkPresenter::class)->notice($server, $user), 'default_domain' => $this->defaultDomain($user, $server)],
            'js_frameworks' => app(JsPresets::class)->choices(),
            'python_frameworks' => app(PythonPresets::class)->choices(),
            'go_frameworks' => GoFrameworks::options(),
            'rust_frameworks' => RustFrameworks::options(),
            'java_frameworks' => JavaFrameworks::options(),
            'runtimes' => collect(Catalog::RUNTIMES)->mapWithKeys(fn(string $runtime): array => [$runtime => [
                'label' => $this->catalog->label($runtime),
                'recommended' => $this->catalog->recommendedLine($runtime),
                'sources' => RuntimeDetector::SOURCES[$runtime],
                'options' => $this->lifecycle->options($runtime),
            ]])->all(),
            'github' => [
                'connections' => SourceProvider::query()
                    ->where('team_id', $server->team_id)
                    ->where('type', SourceProviderType::GitHubApp->value)
                    ->orderBy('name')
                    ->orderBy('id')
                    ->get()
                    ->filter(fn(SourceProvider $provider): bool => $provider->connected() && $provider->usableBy($user, $server->team))
                    ->map(fn(SourceProvider $provider): array => [
                        'id' => $provider->id,
                        'account' => $provider->name,
                        'repositories_href' => route('source-providers.repositories', $provider),
                        'manage_url' => $provider->manageUrl(),
                    ])
                    ->values()
                    ->all(),
                'settings_href' => route('source-providers.index'),
            ],
            'git' => [
                'connections' => SourceProvider::query()
                    ->where('team_id', $server->team_id)
                    ->whereIn('type', array_map(fn(SourceProviderType $type): string => $type->value, LinkRepository::TYPES))
                    ->orderBy('name')
                    ->get()
                    ->filter(fn(SourceProvider $provider): bool => $provider->connected() && $provider->usableBy($user, $server->team))
                    ->sortBy(fn(SourceProvider $provider): int => (int) array_search($provider->type, LinkRepository::TYPES, true))
                    ->map(fn(SourceProvider $provider): array => [
                        'id' => $provider->id,
                        'provider' => $provider->type->label(),
                        'account' => $provider->name,
                        'repositories_href' => route('source-providers.repositories', $provider),
                        'manage_url' => null,
                    ])
                    ->values()
                    ->all(),
            ],
        ];
    }

    /**
     * @return array{domain: string|null, usable: bool, reason: string|null, settings: string|null}|null
     */
    private function defaultDomain(User $user, Server $server): ?array
    {
        $cloud = Edition::current()->isCloud();
        $found = app(DefaultDomainPresenter::class)->forServer($server->team, $server);
        $settings = !$cloud && $server->team !== null && $user->can('update', $server->team) ? route('settings.general') . '#default-domain' : null;

        if ($found === null) {
            return $cloud ? null : ['domain' => null, 'usable' => false, 'reason' => null, 'settings' => $settings];
        }

        return [...$found, 'settings' => $settings];
    }
}

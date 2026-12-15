<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Enums\ServiceKind;
use App\Enums\ServiceStatus;
use App\Jobs\InstallService;
use App\Models\Server;
use App\Models\Service;
use App\Services\Deployment\EnvironmentFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class NewService
{
    private const LOCK_SECONDS = 10;

    private const ADD_PAGE = 'create';

    public function __construct(private readonly EnvironmentFile $variables) {}

    /**
     * @param  array{name: string, command: ?string, folder: ?string, memory_mb: int, variables: ?string, local_network: bool, token: ?string}  $settings
     */
    public function add(Server $server, ServiceKind $kind, array $settings): Service
    {
        $agent = Agent::of($kind);
        $token = $agent?->tokenVariable === null ? null : $settings['token'];
        $variables = $token === null ? $settings['variables'] : $this->withToken((string) $settings['variables'], (string) $agent?->tokenVariable, $token);
        $signedIn = Agent::signedIn($kind, (string) $variables);

        $service = Cache::lock('service-name:' . $server->getKey(), self::LOCK_SECONDS)->block(self::LOCK_SECONDS, function () use ($server, $kind, $settings, $agent, $variables, $signedIn): Service {
            $slug = $this->slug($server, $settings['name']);

            return $server->services()->create([
                'team_id' => $server->team_id,
                'name' => trim($settings['name']),
                'slug' => $slug,
                'system_user' => Service::USER_PREFIX . $slug,
                'kind' => $kind,
                'command' => trim((string) $settings['command']) ?: (string) $agent?->command($slug),
                'folder' => trim((string) $settings['folder'], '/ ') ?: ($agent === null ? null : Agent::FOLDER),
                'memory_mb' => $settings['memory_mb'],
                'variables' => $variables,
                'local_network' => $settings['local_network'],
                'status' => ServiceStatus::Installing,
                'wanted' => $signedIn,
                'awaits_sign_in' => !$signedIn,
            ]);
        });

        activity()->performedOn($service)->withProperties(['kind' => $kind->label()])->log('service_added');
        InstallService::dispatch($service);

        return $service;
    }

    private function withToken(string $variables, string $name, string $token): string
    {
        return $this->variables->assign($variables, $name, $token) ?? ltrim(rtrim($variables) . "\n") . "{$name}=\"{$token}\"\n";
    }

    private function slug(Server $server, string $name): string
    {
        $base = trim(Str::substr(Str::slug($name), 0, Service::MAX_SLUG_LENGTH), '-');
        $slug = $base;

        for ($number = 2; $slug === self::ADD_PAGE || $server->services()->where('slug', $slug)->exists(); $number++) {
            $slug = trim(Str::substr($base, 0, Service::MAX_SLUG_LENGTH - strlen("-{$number}")), '-') . "-{$number}";
        }

        return $slug;
    }
}

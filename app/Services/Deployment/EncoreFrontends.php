<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Detection\Blocker;
use App\Stacks\EncoreFrontend;
use App\Stacks\GoTooling;
use Illuminate\Support\Collection;

final readonly class EncoreFrontends
{
    public function __construct(private EncoreGateways $gateways) {}

    /**
     * @param  array<string, mixed>|null  $stack
     * @return array{name: string, gateways: list<string>, fallback: string}|null
     */
    public static function tooling(Application $application, ?array $stack = null): ?array
    {
        $stack ??= (array) $application->stack;
        $frontend = $stack['language_tooling']['encore_frontend'] ?? null;

        return is_array($frontend) && is_string($frontend['name'] ?? null) && preg_match(EncoreFrontend::NAME, $frontend['name']) === 1
            ? ['name' => $frontend['name'], 'gateways' => array_values(array_filter((array) ($frontend['gateways'] ?? []), fn(mixed $name): bool => is_string($name) && preg_match(GoTooling::ENCORE_NAME, $name) === 1)), 'fallback' => ($frontend['fallback'] ?? null) === 'index' ? 'index' : 'encore']
            : null;
    }

    public function find(Application $looker, string $name): ?Application
    {
        return $this->frontends($looker)
            ->filter(fn(Application $frontend): bool => self::tooling($frontend)['name'] === $name)
            ->sortBy(fn(Application $frontend): array => [$frontend->repository_branch === $looker->repository_branch ? 0 : 1, (string) $frontend->slug])
            ->first();
    }

    public function lookup(Application $looker, string $name): ?Blocker
    {
        $frontend = $this->find($looker, $name);

        return match (true) {
            $frontend === null => new Blocker('framework', "This service looks up the frontend {$name}, and no app on this team from this repository is that frontend.", 'Add the frontend as an app, with Folder set to its folder, then deploy again.'),
            EncoreGateways::urls($frontend) === [] => new Blocker('framework', "This service looks up the frontend {$name}, which has no domain.", "Give {$frontend->name} a domain, then deploy this service again."),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>|null  $stack
     * @return array<string, string>
     */
    public function variables(Application $frontend, ?array $stack = null): array
    {
        $values = [];

        foreach (self::tooling($frontend, $stack)['gateways'] ?? [] as $name) {
            $gateway = $this->gateways->host($frontend, $name);
            $url = $gateway === null || $gateway->is($frontend) ? null : EncoreGateways::urls($gateway)[0] ?? null;

            if ($url !== null) {
                $values = [...$values, ...EncoreFrontend::variables($name, $url)];
            }
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    public function origins(Application $gateway, string $name): array
    {
        return $this->frontends($gateway)
            ->filter(fn(Application $frontend): bool => $frontend->current_release !== null && in_array($name, self::tooling($frontend)['gateways'] ?? [], true) && $this->gateways->host($frontend, $name)?->is($gateway) === true)
            ->flatMap(fn(Application $frontend): array => EncoreGateways::urls($frontend))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, Application>
     */
    private function frontends(Application $other): Collection
    {
        return Application::query()
            ->where('team_id', $other->team_id)
            ->whereIn('type', [ApplicationType::Js->value, ApplicationType::Static->value])
            ->whereKeyNot($other->getKey())
            ->orderBy('slug')
            ->get()
            ->filter(fn(Application $frontend): bool => self::tooling($frontend) !== null && EncoreServices::sameRepository($frontend, $other))
            ->values();
    }
}

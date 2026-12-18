<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\RouteKeys;
use App\Services\Teams\TeamAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

final class Breadcrumbs
{
    private const SETTINGS = [
        'settings.general' => 'General',
        'teams.index' => 'Team',
        'source-providers.index' => 'Git',
        'cloud-providers.index' => 'Cloud providers',
        'settings.ai' => 'AI',
        'settings.notifications' => 'Notifications',
        'api-tokens.index' => 'API tokens',
        'settings.billing' => 'Billing',
    ];

    private const ACCOUNT = ['profile.edit' => 'Profile', 'security.edit' => 'Security'];

    private const SERVER_PAGES = [
        'servers.hardening' => 'Hardening',
        'servers.network' => 'Network',
        'servers.terminal' => 'Terminal',
        'servers.terminal.show' => 'Terminal',
        'servers.activity' => 'Activity',
        'servers.logs' => 'Logs',
        'servers.databases.index' => 'Databases',
        'servers.services.index' => 'Services',
        'servers.applications.create' => 'Add an app',
    ];

    private const APPLICATION_PAGES = ['servers.applications.releases.index' => 'Releases', 'servers.applications.deployments.index' => 'Deployments', 'servers.applications.setup.edit' => 'Edit setup', 'servers.applications.logs' => 'Logs'];

    public function __construct(private readonly TeamAccess $access) {}

    /**
     * @return list<array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}>
     */
    public function for(Request $request, ?Team $team, ?User $user): array
    {
        if ($team === null || $user === null) {
            return [];
        }

        $route = $request->route();
        $name = $route instanceof Route ? (string) $route->getName() : '';
        $fleet = self::crumb('Fleet', route('dashboard'));
        $settings = self::crumb('Settings', route('settings.general'));
        $project = $this->bound($route, Project::class, $user);
        $server = $this->bound($route, Server::class, $user);
        $application = $this->bound($route, Application::class, $user);
        $database = $this->bound($route, ManagedDatabase::class, $user);
        $service = $this->bound($route, Service::class, $user);

        return [self::crumb($team->name, route('dashboard')), ...match (true) {
            $name === 'dashboard' => [self::crumb('Fleet')],
            $name === 'projects.index' => [$fleet, self::crumb('Projects')],
            $name === 'servers.create' => [$fleet, self::crumb('Provision a server')],
            $name === 'applications.new' => [$fleet, self::crumb('Add an app')],
            $name === 'services.new' => [$fleet, self::crumb('Add a service')],
            $name === 'deployments.index' => [self::crumb('Deployments')],
            $name === 'releases.index' => [self::crumb('Releases')],
            $name === 'audit-log.index' => [self::crumb('Audit log')],
            $name === 'setup.show' => [self::crumb('Finish setup')],
            isset(self::SETTINGS[$name]) => [$settings, self::crumb(self::SETTINGS[$name])],
            $name === 'settings.removal.show' => [$settings, self::crumb('General', route('settings.general')), self::crumb('Remove Coresmith')],
            isset(self::ACCOUNT[$name]) => [self::crumb('Your account', route('profile.edit')), self::crumb(self::ACCOUNT[$name])],
            $name === 'projects.show' && $project instanceof Project => [self::crumb('Projects', route('projects.index')), self::crumb($project->name, switch: self::switchTo($project))],
            $application instanceof Application => $this->application($user, $application, $name, $this->bound($route, Deployment::class, $user), $fleet),
            $database instanceof ManagedDatabase => [...$this->place($user, $database, $fleet), ...$this->database($database, $name)],
            $service instanceof Service => $this->service($user, $service, $name, $fleet),
            $server instanceof Server => $this->server($server, $name, $fleet),
            default => [],
        }];
    }

    public function subject(Request $request, ?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $route = $request->route();

        return match (true) {
            ($application = $this->bound($route, Application::class, $user)) instanceof Application => 'app:' . $application->getKey(),
            ($database = $this->bound($route, ManagedDatabase::class, $user)) instanceof ManagedDatabase => 'database:' . $database->getKey(),
            ($service = $this->bound($route, Service::class, $user)) instanceof Service => 'service:' . $service->getKey(),
            ($server = $this->bound($route, Server::class, $user)) instanceof Server => 'server:' . $server->getKey(),
            ($project = $this->bound($route, Project::class, $user)) instanceof Project => 'project:' . $project->getKey(),
            default => null,
        };
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private function bound(?Route $route, string $class, User $user): ?object
    {
        foreach ($route?->parameters() ?? [] as $value) {
            if ($value instanceof $class) {
                return $user->can('view', $value) ? $value : null;
            }
        }

        return null;
    }

    /**
     * @param  array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}  $fleet
     * @return list<array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}>
     */
    private function server(Server $server, string $name, array $fleet): array
    {
        if ($name === 'servers.show') {
            return [$fleet, self::crumb($server->name, null, true, self::switchTo($server))];
        }

        $trail = [$fleet, self::crumb($server->name, route('servers.show', $server), true, self::switchTo($server))];

        return match (true) {
            $name === 'servers.databases.create' => [...$trail, self::crumb('Databases', route('servers.databases.index', $server)), self::crumb('Create a database')],
            $name === 'servers.services.create' => [...$trail, self::crumb('Services', route('servers.services.index', $server)), self::crumb('Add a service')],
            isset(self::SERVER_PAGES[$name]) => [...$trail, self::crumb(self::SERVER_PAGES[$name])],
            default => $trail,
        };
    }

    /**
     * @param  array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}  $fleet
     * @return list<array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}>
     */
    private function application(User $user, Application $application, string $name, ?Deployment $deployment, array $fleet): array
    {
        $place = $this->place($user, $application, $fleet);

        if ($name === 'servers.applications.show') {
            return [...$place, self::crumb($application->name, null, true, self::switchTo($application))];
        }

        $trail = [...$place, self::crumb($application->name, route('servers.applications.show', [app(RouteKeys::class)->server($application->server_id), $application]), true, self::switchTo($application))];
        $release = $deployment instanceof Deployment ? Formats::release($deployment->release) : null;

        return match (true) {
            $name === 'servers.applications.deployments.show' => [...$trail, self::crumb('Deploy'), ...($release === null ? [] : [self::crumb($release, null, true)])],
            isset(self::APPLICATION_PAGES[$name]) => [...$trail, self::crumb(self::APPLICATION_PAGES[$name])],
            default => $trail,
        };
    }

    /**
     * @return list<array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}>
     */
    private function database(ManagedDatabase $database, string $name): array
    {
        $page = match ($name) {
            'servers.databases.queries.index' => 'Slow queries',
            'servers.databases.data.index', 'servers.databases.keys.index' => 'Data',
            default => null,
        };

        return $page === null
            ? [self::crumb($database->name, null, true)]
            : [self::crumb($database->name, route('servers.databases.show', [app(RouteKeys::class)->server($database->server_id), $database]), true), self::crumb($page)];
    }

    /**
     * @param  array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}  $fleet
     * @return list<array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}>
     */
    private function service(User $user, Service $service, string $name, array $fleet): array
    {
        $server = $service->server;
        $visible = $server instanceof Server && $this->access->canSeeServer($user, $server);
        $trail = [$fleet, self::crumb((string) $server?->name, $visible ? route('servers.show', $server) : null, true, $visible ? self::switchTo($server) : null)];

        return $name === 'servers.services.logs'
            ? [...$trail, self::crumb($service->name, route('servers.services.show', [app(RouteKeys::class)->server($service->server_id), $service]), true), self::crumb('Logs')]
            : [...$trail, self::crumb($service->name, null, true)];
    }

    /**
     * @param  array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}  $fleet
     * @return list<array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}>
     */
    private function place(User $user, Application|ManagedDatabase $subject, array $fleet): array
    {
        $project = $subject->project;

        if ($project instanceof Project && $this->access->canSeeProject($user, $project)) {
            return [self::crumb($project->name, route('projects.show', $project), switch: self::switchTo($project))];
        }

        $server = $subject->server;
        $visible = $server instanceof Server && $this->access->canSeeServer($user, $server);

        return [$fleet, self::crumb((string) $server?->name, $visible ? route('servers.show', $server) : null, true, $visible ? self::switchTo($server) : null)];
    }

    /**
     * @param  array{kind: string, id: string}|null  $switch
     * @return array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}
     */
    private static function crumb(string $label, ?string $href = null, bool $mono = false, ?array $switch = null): array
    {
        return ['label' => $label, 'href' => $href, 'mono' => $mono, 'switch' => $switch];
    }

    /**
     * @return array{kind: string, id: string}
     */
    private static function switchTo(Server|Application|Project $subject): array
    {
        return ['kind' => match (true) {
            $subject instanceof Server => 'server',
            $subject instanceof Application => 'application',
            default => 'project',
        }, 'id' => (string) $subject->getKey()];
    }
}

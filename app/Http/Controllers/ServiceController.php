<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PlanFeature;
use App\Enums\ServiceAction;
use App\Enums\ServiceStatus;
use App\Http\Requests\Service\StoreServiceRequest;
use App\Http\Requests\Service\UpdateServiceRequest;
use App\Jobs\ChangeService;
use App\Jobs\InstallService;
use App\Jobs\RemoveService;
use App\Models\Server;
use App\Models\Service;
use App\Services\Billing\PlanGate;
use App\Services\Panel\Paging;
use App\Services\Panel\ServerPresenter;
use App\Services\Panel\ServicePresenter;
use App\Services\Services\Agent;
use App\Services\Services\NewService;
use App\Services\Teams\TeamAccess;
use App\Services\Terminal\TerminalOpening;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ServiceController extends Controller
{
    public const PER_PAGE = 50;

    public function index(Request $request, Server $server, ServerPresenter $servers, ServicePresenter $presenter, TeamAccess $access): Response|RedirectResponse
    {
        if ($server->trashed()) {
            return $this->destroyedServer($server);
        }

        $this->authorize('view', $server);

        $services = $access->servicesOn($request->user(), $server)->orderBy('name')->orderBy('id')->paginate(self::PER_PAGE)->withQueryString()->fragment('services');

        if ($services->isEmpty() && $services->currentPage() > 1) {
            return redirect()->to($services->url($services->lastPage()));
        }

        return Inertia::render('servers/Services', [
            'server' => $servers->header($server, $request->user()),
            'services' => $services->getCollection()->map(fn(Service $service): array => $presenter->row($service->setRelation('server', $server)))->values(),
            'pages' => Paging::present($services),
            'can' => ['create' => $request->user()->can('create', [Service::class, $server])],
        ]);
    }

    public function create(Request $request, Server $server, ServicePresenter $presenter): Response
    {
        $this->authorize('create', [Service::class, $server]);

        return Inertia::render('services/Create', [
            'server' => ['id' => $server->id, 'name' => $server->name, 'href' => route('servers.services.index', $server)],
            ...$presenter->form($server, $request->user()),
        ]);
    }

    public function store(StoreServiceRequest $request, Server $server, NewService $creator, PlanGate $plans): RedirectResponse
    {
        $kind = $request->kind();

        if ($kind->isAgent()) {
            $plans->ensureIncludes($server->team, PlanFeature::Agents, $request->user());
        }

        $service = $creator->add($server, $kind, [
            'name' => $request->string('name')->value(),
            'command' => $request->input('command'),
            'folder' => $request->input('folder'),
            'memory_mb' => $request->integer('memory_mb'),
            'variables' => $request->input('variables'),
            'local_network' => $request->boolean('local_network') && $request->user()->can('update', $server),
            'token' => $request->input('token'),
        ]);

        return to_route('servers.services.show', [$server, $service]);
    }

    public function show(Request $request, Server $server, Service $service, ServicePresenter $presenter, TeamAccess $access, TerminalOpening $terminals): Response
    {
        $this->authorize('view', $service);

        $user = $request->user();

        return Inertia::render('services/Show', [
            'server' => ['id' => $server->id, 'key' => (string) $server->getRouteKey(), 'name' => $server->name, 'href' => $access->canSeeServer($user, $server) ? route('servers.services.index', $server) : null],
            'service' => $presenter->page($service->setRelation('server', $server), $user),
            'variables' => $user->can('update', $service) ? (string) $service->variables : null,
            'memory' => $presenter->memoryOptions($server, $service->memory_mb),
            'terminal' => ['asks_password' => !$terminals->confirmed($request), 'unavailable' => $terminals->unavailable($server)],
            'can' => [
                'update' => $user->can('update', $service),
                'delete' => $user->can('delete', $service),
                'logs' => $user->can('viewLogs', $service),
                'terminal' => $user->can('openTerminal', $service),
            ],
        ]);
    }

    public function update(UpdateServiceRequest $request, Server $server, Service $service): RedirectResponse
    {
        abort_unless($service->status === ServiceStatus::Ready, 409);

        $allowed = $request->user()->can('changeLocalNetwork', $service) ? $request->boolean('local_network') : $service->local_network;

        $service->forgetTrouble()->forceFill([
            'command' => trim($request->string('command')->value()),
            'folder' => trim((string) $request->input('folder'), '/ ') ?: null,
            'memory_mb' => $request->integer('memory_mb'),
            'variables' => $request->input('variables'),
            'local_network' => $allowed,
            'awaits_sign_in' => $service->awaits_sign_in && !Agent::signedIn($service->kind, (string) $request->input('variables')),
        ])->save();

        activity()->performedOn($service)->withProperties(['by' => $request->user()->name])->log('service_changed');
        ChangeService::dispatch($service, ServiceAction::Apply);

        return back()->with('success', $service->wanted ? 'Saved. The service is restarting with its new settings.' : 'Saved.');
    }

    public function retry(Server $server, Service $service): RedirectResponse
    {
        $this->authorize('update', $service);
        abort_unless($service->status === ServiceStatus::Failed || ($service->status === ServiceStatus::Installing && $service->isStuck()), 409);

        $service->forceFill(['status' => ServiceStatus::Installing, 'step' => null, 'error' => null])->save();
        InstallService::dispatch($service);

        return back()->with('success', "Setting up {$service->name} again.");
    }

    public function destroy(Request $request, Server $server, Service $service): RedirectResponse
    {
        $this->authorize('delete', $service);
        abort_if(in_array($service->status, [ServiceStatus::Installing, ServiceStatus::Removing], true) && !$service->isStuck(), 409);

        $before = $service->isStuck() ? ServiceStatus::Failed : $service->status;
        $service->forgetTrouble()->forceFill(['status' => ServiceStatus::Removing, 'error' => null])->save();
        RemoveService::dispatch($service, $before);

        $back = app(TeamAccess::class)->canSeeServer($request->user(), $server) ? to_route('servers.services.index', $server) : to_route('dashboard');

        return $back->with('success', "Deleting {$service->name} and everything in its home folder.");
    }
}

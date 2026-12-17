<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiTask;
use App\Enums\CancelOutcome;
use App\Enums\DeploymentStatus;
use App\Jobs\DeployApplication;
use App\Jobs\RollbackApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use App\Services\AutoDeploy\AutoDeploy;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Database\MissingExtension;
use App\Services\Deployment\DeployGuard;
use App\Services\Deployment\DeploymentCancellation;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Panel\AiPresenter;
use App\Services\Panel\DeploymentPresenter;
use App\Services\Panel\Formats;
use App\Services\Panel\Realtime;
use App\Services\Teams\TeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class DeploymentController extends Controller
{
    public const LOG_PIECE_BYTES = 262_144;

    public const ORIGINS = ['fleet', 'deployments', 'app', 'app-deployments', 'releases', 'setup', 'project'];

    public function deploy(Request $request, Server $server, Application $application, DeployGuard $guard): RedirectResponse
    {
        $this->authorize('deploy', $application);

        abort_unless($application->server_id === $server->id, 404);

        $from = in_array($request->input('from'), self::ORIGINS, true) ? $request->input('from') : 'fleet';
        $notOurs = "That commit isn't one of {$application->name}'s releases.";
        $commit = $request->validate([
            'commit' => ['nullable', 'string', 'regex:' . AutoDeploy::COMMIT, Rule::exists('deployments', 'commit_hash')->where('application_id', $application->id)->where('status', DeploymentStatus::Succeeded->value)],
        ], ['commit.regex' => $notOurs, 'commit.exists' => $notOurs])['commit'] ?? null;
        $refusal = $guard->refusal($application);

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        $deployment = Deployment::create([
            'application_id' => $application->id,
            'triggered_by' => $request->user()?->id,
            'branch' => $application->repository_branch,
            'fresh' => $request->boolean('fresh'),
            'pinned_commit' => $commit,
        ]);

        DeployApplication::dispatch($deployment, now()->format('Ymd-His'));

        $what = match (true) {
            $commit !== null => "Deploying {$application->name} at commit " . substr($commit, 0, 7) . '.',
            $deployment->fresh => "Deploying {$application->name} from scratch.",
            default => "Deploying {$application->name}.",
        };

        return to_route('servers.applications.deployments.show', [$server, $application, $deployment, 'from' => $from])
            ->with('success', $what . ' The current release keeps serving until the new one goes live.');
    }

    public function show(Request $request, Server $server, Application $application, Deployment $deployment, DeploymentPhases $phases): Response
    {
        $this->authorize('view', $application);

        abort_unless($application->server_id === $server->id, 404);
        abort_unless($deployment->application_id === $application->id, 404);

        $deployment->setRelation('application', $application->setRelation('server', $server));

        return Inertia::render('deployments/Show', [
            'server' => ['id' => $server->id, 'name' => $server->name, 'href' => app(TeamAccess::class)->canSeeServer($request->user(), $server) ? route('servers.show', $server) : null],
            'application' => [
                'id' => $application->id,
                'name' => $application->name,
                'href' => route('servers.applications.show', [$server, $application]),
                'releases_href' => route('servers.applications.releases.index', [$server, $application]),
                'deploy_href' => route('servers.applications.deploy', [$server, $application]),
                'setup_href' => $request->user()->can('update', $application) ? route('servers.applications.setup.edit', [$server, $application]) : null,
                'script_href' => $request->user()->can('update', $application) ? route('servers.applications.show', [$server, $application, 'script' => 'edit']) : null,
                'extensions_href' => $this->extensions($deployment, $application, $request->user()),
                'current_release' => Formats::release($application->current_release),
            ],
            'deployment_links' => [
                'cancel' => route('servers.applications.deployments.cancel', [$server, $application, $deployment]),
                'log' => route('servers.applications.deployments.log', [$server, $application, $deployment]),
            ],
            'deployment' => self::present($deployment, $phases),
            'back' => $this->back((string) $request->query('from'), $server, $application, $request->user()),
            'streaming' => Realtime::available(),
            'can' => ['deploy' => $request->user()->can('deploy', $application)],
            'ai' => $deployment->status === DeploymentStatus::Failed && $request->user()->can('viewLogs', $application) && $application->team !== null
                ? AiPresenter::panel($deployment, AiTask::ExplainDeploy, $request->user(), $application->team, route('servers.applications.deployments.ai.store', [$server, $application, $deployment]))
                : null,
        ]);
    }

    public function rollback(Request $request, Server $server, Application $application): RedirectResponse
    {
        $this->authorize('deploy', $application);

        abort_unless($application->server_id === $server->id, 404);

        $validated = $request->validate([
            'release' => ['nullable', 'string', 'regex:' . RollbackApplication::RELEASE_PATTERN, Rule::exists('deployments', 'release')->where('application_id', $application->id)->where('server_id', $application->server_id)],
        ], [
            'release.exists' => "That release isn't on {$server->name}, so there's nothing to roll back to. Deploy its commit instead.",
        ]);

        $moving = $application->activeMove()->with('toServer')->first();

        if ($moving?->deploying() === true) {
            return back()->with('error', "{$application->name} is moving to {$moving->toServer?->name}. Roll back once the move finishes.");
        }

        if ($application->deployments()->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Running->value])->exists()) {
            return back()->with('error', "A deploy is running for {$application->name}. Cancel it or let it finish, then roll back.");
        }

        $refusal = CloudTask::refusal($server, 'Roll back');

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        RollbackApplication::dispatch($application, $validated['release'] ?? null);

        $target = isset($validated['release']) ? ' to releases/' . Formats::release($validated['release']) : ' to the previous release';

        return back()->with('success', "Rolling back{$target}. Nothing is rebuilt.");
    }

    public function cancel(Request $request, Server $server, Application $application, Deployment $deployment, DeploymentCancellation $cancellation): RedirectResponse
    {
        $this->authorize('deploy', $application);

        abort_unless($application->server_id === $server->id, 404);
        abort_unless($deployment->application_id === $application->id, 404);

        return match ($cancellation->request($deployment, $request->user())) {
            CancelOutcome::Cancelled => back()->with('success', 'Cancelled before it started. Nothing changed.'),
            CancelOutcome::Requested, CancelOutcome::AlreadyRequested => back()->with('success', 'Cancelling. The current release keeps serving.'),
            CancelOutcome::TooLate => back()->with('error', 'Migrations have started, so this deploy finishes on its own. Roll back afterwards if you need to.'),
            CancelOutcome::Blueprint => back()->with('error', "This app deploys with its own deploy script, which can run migrations, so it can't be stopped partway."),
            CancelOutcome::Finished => back()->with('error', 'This deploy has already finished.'),
        };
    }

    public function log(Request $request, Server $server, Application $application, Deployment $deployment, DeploymentPhases $phases): JsonResponse
    {
        $this->authorize('view', $application);

        abort_unless($application->server_id === $server->id, 404);
        abort_unless($deployment->application_id === $application->id, 404);

        $deployment->setRelation('application', $application->setRelation('server', $server));
        $log = (string) $deployment->log;
        $from = max(0, min($request->integer('from'), strlen($log)));

        while ($from > 0 && $from < strlen($log) && (ord($log[$from]) & 0xC0) === 0x80) {
            $from--;
        }

        return response()->json([
            'from' => $from,
            'text' => mb_strcut($log, $from, self::LOG_PIECE_BYTES, 'UTF-8'),
            'bytes' => strlen($log),
            'deployment' => self::presentStatus($deployment, $phases),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentStatus(Deployment $deployment, DeploymentPhases $phases): array
    {
        return array_diff_key(self::present($deployment, $phases), ['log' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(Deployment $deployment, DeploymentPhases $phases): array
    {
        $states = $phases->states($deployment);
        $failed = collect($states)->firstWhere('state', 'failed');

        return [
            'id' => $deployment->id,
            'status' => $deployment->status->value,
            'state' => DeploymentPresenter::state($deployment),
            'log' => (string) $deployment->log,
            'log_bytes' => strlen((string) $deployment->log),
            'phases' => $states,
            'failed_phase' => $failed['key'] ?? null,
            'failure_reason' => $deployment->failure_reason,
            'missing_extension' => $deployment->status === DeploymentStatus::Failed && $deployment->application !== null ? MissingExtension::offer(MissingExtension::name((string) $deployment->log), $deployment->application) : null,
            'live_answer' => $deployment->live_status === null ? null : ['status' => $deployment->live_status, 'detail' => $deployment->live_detail],
            'start_failed' => (bool) $deployment->start_failed,
            'failed_worker' => $deployment->failed_worker,
            'failed_step' => $deployment->failed_step,
            'reached_users' => DeploymentPresenter::reachedUsers($deployment),
            'cancel_requested' => $deployment->cancel_requested_at !== null,
            'cancelled_by' => $deployment->cancelledBy?->name,
            'cancellable' => DeploymentCancellation::cancellable($deployment),
            'release' => Formats::release($deployment->release),
            'branch' => $deployment->branch,
            'commit' => $deployment->commit_hash === null ? null : substr($deployment->commit_hash, 0, 7),
            'commit_message' => $deployment->commit_message,
            'tag' => $deployment->tag,
            'started_at' => $deployment->started_at?->toIso8601String(),
            'finished_at' => $deployment->finished_at?->toIso8601String(),
            'created_at' => $deployment->created_at?->toIso8601String(),
        ];
    }

    private function extensions(Deployment $deployment, Application $application, User $viewer): ?string
    {
        $database = MissingExtension::database($application);

        return $database !== null && $viewer->can('configure', $database) ? route('servers.databases.show', [$database->server, $database, 'deploy' => $deployment->id]) : null;
    }

    /**
     * @return array{label: string, href: string}
     */
    private function back(string $from, Server $server, Application $application, User $viewer): array
    {
        $project = $application->project;
        $app = ['label' => $application->name, 'href' => route('servers.applications.show', [$server, $application])];

        return match ($from) {
            'app' => $app,
            'project' => $project instanceof Project && app(TeamAccess::class)->canSeeProject($viewer, $project) ? ['label' => $project->name, 'href' => route('projects.show', $project)] : $app,
            'deployments' => ['label' => 'Deployments', 'href' => route('deployments.index')],
            'app-deployments' => ['label' => 'Deployments', 'href' => route('servers.applications.deployments.index', [$server, $application])],
            'releases' => ['label' => 'Releases', 'href' => route('servers.applications.releases.index', [$server, $application])],
            default => ['label' => 'Fleet', 'href' => route('dashboard')],
        };
    }
}

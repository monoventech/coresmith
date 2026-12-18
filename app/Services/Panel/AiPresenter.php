<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\AiOffReason;
use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Enums\Edition;
use App\Enums\Plan;
use App\Enums\PlanFeature;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Team;
use App\Models\User;
use App\Services\Ai\AiRequests;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

final class AiPresenter
{
    public const LIMITED = "You've reached the limit on AI answers for now. Ask again later.";

    private const SETTINGS = [
        'environment' => ['Open Environment', 'environment'],
        'deploy_script' => ['Open Deploy script', null],
        'runtime' => ['Open Runtime', 'runtime'],
        'php_limits' => ['Open PHP limits', 'runtime'],
        'domains' => ['Open Domains', 'domains'],
        'processes' => ['Open Processes', 'processes'],
        'cron_jobs' => ['Open Cron jobs', 'schedule'],
        'edit_setup' => ['Open Edit setup', null],
        'git' => ['Open Git settings', null],
    ];

    /**
     * @return array<string, mixed>
     */
    public static function request(AiRequest $request, User $viewer): array
    {
        $application = self::application($request);

        if ($request->status === AiRequestStatus::Pending && $request->created_at?->lt(now()->subMinutes(AiRequests::PENDING_MINUTES)) === true) {
            $request = (clone $request)->forceFill(['status' => AiRequestStatus::Failed, 'error' => 'failed']);
        }

        $finished = $request->status !== AiRequestStatus::Pending;

        return [
            'id' => $request->id,
            'status' => $request->status->value,
            'answer' => $request->status === AiRequestStatus::Done ? self::answer((array) $request->answer, $request->task, $application, $viewer) : null,
            'model' => $request->model_label,
            'seconds' => $finished && $request->created_at !== null && $request->updated_at !== null ? max(1, (int) round($request->created_at->diffInSeconds($request->updated_at))) : null,
            'error' => $finished ? self::error($request, $viewer) : null,
            'rating' => $request->rating,
            'off' => null,
        ];
    }

    /**
     * @return array{ask: ?string, off: ?array{message: string, action: ?string, href: ?string, disabled: bool}, latest: ?array<string, mixed>}|null
     */
    public static function panel(Model $subject, AiTask $task, User $viewer, Team $team, string $ask): ?array
    {
        $status = app(ModelSource::class)->status($team);

        if (!$status->isOn()) {
            $message = self::offMessage($status, $viewer, $team);

            if ($message === null) {
                return null;
            }

            $linked = $viewer->can('manageAi', $team) && in_array($status->off, [AiOffReason::NotSetUp, AiOffReason::KeyRefused], true);
            [$lead, $action] = $linked ? explode('. ', $message, 2) + [1 => ''] : [$message, ''];
            $upgrade = self::upgrade($status, $viewer, $team);

            return ['ask' => null, 'off' => [
                'message' => $linked ? "{$lead}." : $message,
                'action' => $linked ? rtrim($action, '.') : $upgrade['label'] ?? null,
                'href' => $linked ? route('settings.ai') : $upgrade['href'] ?? null,
                'disabled' => self::blocked($status) !== null,
            ], 'latest' => null];
        }

        $latest = AiRequest::query()->forSubject($subject, $task)->where('team_id', $team->getKey())->latest()->latest('id')->first();

        return ['ask' => $ask, 'off' => null, 'latest' => $latest === null ? null : self::request($latest, $viewer)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function off(AiStatus $status, User $viewer, Team $team): array
    {
        return ['id' => null, 'status' => 'off', 'answer' => null, 'model' => null, 'seconds' => null, 'error' => null, 'rating' => null, 'off' => [...$status->toArray(), 'message' => self::offMessage($status, $viewer, $team)]];
    }

    public static function offMessage(AiStatus $status, User $viewer, Team $team): ?string
    {
        $owner = $viewer->can('manageAi', $team);

        return match ($status->off) {
            AiOffReason::NotSetUp => $owner ? 'AI can explain failures like this. Connect a provider in Settings › AI.' : null,
            AiOffReason::KeyRefused => self::keyRefused((string) $status->provider, $owner),
            default => self::blockedFor($status, $viewer, $team),
        };
    }

    /**
     * @return array{href: ?string, off: ?string, upgrade: array{label: string, href: string}|null}
     */
    public static function button(?Team $team, string $href, User $viewer): array
    {
        $status = $team === null ? null : app(ModelSource::class)->status($team);

        return [
            'href' => $status?->isOn() === true ? $href : null,
            'off' => $status === null || $team === null ? null : self::blockedFor($status, $viewer, $team),
            'upgrade' => $status === null || $team === null ? null : self::upgrade($status, $viewer, $team),
        ];
    }

    /**
     * @return array{label: string, href: string}|null
     */
    private static function upgrade(AiStatus $status, User $viewer, Team $team): ?array
    {
        return match (true) {
            $status->off === AiOffReason::NotInPlan => self::switchToPro($viewer, $team),
            $status->off === AiOffReason::AllowanceUsed && $viewer->can('manageAi', $team) => ['label' => 'Use your own provider', 'href' => route('settings.ai')],
            default => null,
        };
    }

    /**
     * @return array{label: string, href: string}|null
     */
    public static function switchToPro(User $viewer, Team $team): ?array
    {
        return $viewer->can('manageBilling', $team) ? ['label' => 'Switch to Pro', 'href' => route('settings.billing', ['plan' => Plan::Pro->value])] : null;
    }

    private static function blockedFor(AiStatus $status, User $viewer, Team $team): ?string
    {
        $message = self::blocked($status);

        return $status->off === AiOffReason::NotInPlan && $message !== null && self::upgrade($status, $viewer, $team) === null
            ? "{$message} Ask an owner to switch to Pro."
            : $message;
    }

    private static function blocked(AiStatus $status): ?string
    {
        return match ($status->off) {
            AiOffReason::ReadOnly => 'Pick a plan to use AI help again.',
            AiOffReason::NotInPlan => PlanFeature::AiHelp->note(),
            AiOffReason::Paused => 'AI help is paused for this team. Contact support to turn it back on.',
            AiOffReason::AllowanceUsed => $status->limit === null || $status->resetsAt === null ? null : "Your team has used its {$status->limit} Coresmith AI answers for {$status->resetsAt->subMonth()->format('F')}. More arrive on {$status->resetsAt->format('j F')}.",
            default => null,
        };
    }

    private static function error(AiRequest $request, User $viewer): ?string
    {
        $provider = (string) (collect((array) $request->attempts)->last(fn(mixed $attempt): bool => is_array($attempt) && ($attempt['outcome'] ?? null) === $request->error)['provider'] ?? 'The provider');
        $team = $request->team;

        return match ($request->error) {
            null => $request->status === AiRequestStatus::Refused ? self::declined($request->task) : null,
            'key_refused' => self::ownKey($request) ? self::keyRefused($provider, $team !== null && $viewer->can('manageAi', $team)) : "AI couldn't answer this time. Ask again in a minute.",
            'busy' => "{$provider} is busy right now. Ask again in a minute.",
            'failed' => match (in_array('unchecked', array_column((array) $request->attempts, 'outcome'), true) ? $request->task : null) {
                AiTask::WriteCron => "AI couldn't turn that into a schedule. Try other words, or pick one below.",
                AiTask::WriteQuery => "AI couldn't write that. Say it in other words, or name the table you mean.",
                default => "AI couldn't answer this time. Ask again in a minute.",
            },
            'refused' => self::declined($request->task),
            'read_expired' => 'Coresmith read the repository too long ago. Check it again, then ask.',
            'no_errors' => 'Those errors are no longer in the logs Coresmith keeps. Ask about the errors on screen now.',
            'nothing_stuck' => "Coresmith isn't stuck on that any more.",
            'no_tables' => 'This database has no tables yet, so AI has nothing to go on.',
            'tables_unread' => "Coresmith couldn't read the database's tables, so AI has nothing to go on. Check the server is online, then ask again.",
            'query_gone' => "That query isn't in the list any more. Reload the page.",
            'subject_gone' => "That's gone now, so there's nothing for AI to read.",
            default => $team !== null && in_array($request->error, array_column(AiOffReason::cases(), 'value'), true)
                ? self::offMessage(AiStatus::off(AiOffReason::from($request->error), $provider), $viewer, $team) ?? "AI couldn't answer this time. Ask again in a minute."
                : "AI couldn't answer this time. Ask again in a minute.",
        };
    }

    private static function declined(AiTask $task): string
    {
        return match ($task) {
            AiTask::ReviewDeployScript => 'The AI declined to read this script. That can happen when a script quotes attacks or exploits.',
            AiTask::ExplainQuery => 'The AI declined to read this query.',
            AiTask::WriteQuery => 'The AI declined to write that.',
            default => 'The AI declined to read this log. That can happen when a log quotes attacks or exploits.',
        };
    }

    private static function ownKey(AiRequest $request): bool
    {
        if (Edition::current()->isSelfHosted()) {
            return true;
        }

        $ref = (string) (collect((array) $request->attempts)->last(fn(mixed $attempt): bool => is_array($attempt) && ($attempt['outcome'] ?? null) === 'key_refused')['ref'] ?? '');

        return $ref !== '' && AiProvider::withTrashed()->where('team_id', $request->team_id)->whereKey($ref)->exists();
    }

    private static function keyRefused(string $provider, bool $owner): string
    {
        return $owner ? "{$provider} refused the key. Replace it in Settings › AI." : "{$provider} refused the key. Ask an owner to replace it in Settings › AI.";
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private static function answer(array $answer, AiTask $task, ?Application $application, User $viewer): array
    {
        $link = fn(mixed $setting): ?array => self::setting(is_string($setting) ? $setting : 'none', $application, $viewer);

        return match ($task) {
            AiTask::ExplainDeploy => [...$answer, 'setting' => $link($answer['setting'] ?? null)],
            AiTask::ExplainErrors => [...$answer, 'issues' => array_map(fn(array $issue): array => [...$issue, 'setting' => $link($issue['setting'] ?? null)], (array) ($answer['issues'] ?? []))],
            default => $answer,
        };
    }

    /**
     * @return array{key: string, label: string, href: string}|null
     */
    private static function setting(string $setting, ?Application $application, User $viewer): ?array
    {
        if (!isset(self::SETTINGS[$setting]) || $application === null || $application->server === null) {
            return null;
        }

        [$label, $anchor] = self::SETTINGS[$setting];
        $route = [$application->server, $application];

        $href = match ($setting) {
            'deploy_script' => $viewer->can('update', $application) ? route('servers.applications.show', [...$route, 'script' => 'edit']) : null,
            'edit_setup' => $viewer->can('update', $application) ? route('servers.applications.setup.edit', $route) : null,
            'git' => Route::has('source-providers.index') ? route('source-providers.index') : null,
            default => route('servers.applications.show', $route) . "#{$anchor}",
        };

        return $href === null ? null : ['key' => $setting, 'label' => $label, 'href' => $href];
    }

    private static function application(AiRequest $request): ?Application
    {
        $subject = $request->subject;

        return match (true) {
            $subject instanceof Deployment => $subject->application,
            $subject instanceof Application => $subject,
            default => null,
        };
    }
}

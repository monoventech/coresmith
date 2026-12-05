<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\AiProviderType;
use App\Enums\AiTask;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\AiSetting;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

final class AiFixtures
{
    public const DEPLOY_LOG = [
        '[09:15:00] clone: fetching over https',
        'Cloning into release 20261205-0915',
        '[09:15:03] deps: installing dependencies',
        '$ npm ci',
        'added 312 packages in 9s',
        '[09:15:40] build: building the release',
        '$ npm run build',
        '> vite build',
        'transforming...',
        'error during build:',
        'Could not resolve "./components/Chart.vue" from "resources/js/app.js"',
        '[09:15:52] deploy failed: Build assets failed',
    ];

    public static function team(string $type = 'anthropic', string $main = 'claude-opus-5-5', ?string $small = null, bool $enabled = true, array $provider = []): Team
    {
        $team = Team::factory()->owned()->create();
        $connected = AiProvider::factory()->for($team)->create([
            'type' => $type,
            'models' => array_values(array_filter([$main, $small])),
            ...(AiProviderType::from($type)->needsAddress() ? ['api_key' => null, 'base_url' => 'http://10.0.0.12:11434'] : []),
            ...$provider,
        ]);

        AiSetting::factory()->for($team)->create([
            'enabled' => $enabled,
            'main_provider_id' => $connected->id,
            'main_model' => $main,
            'small_provider_id' => $small === null ? null : $connected->id,
            'small_model' => $small,
        ]);

        return $team->fresh();
    }

    public static function application(?Team $team = null, array $env = [], array $attributes = [], array $server = []): Application
    {
        $team ??= Team::factory()->owned()->create();
        $host = Server::factory()->for($team)->create(['meta' => ['timezone' => 'UTC'], ...$server]);

        return Application::factory()->for($team)->for($host)->create([
            'type' => 'js',
            'framework' => 'vue',
            'env_variables' => collect($env)->map(fn(string $value, string $key): string => "{$key}={$value}")->implode("\n"),
            ...$attributes,
        ]);
    }

    public static function failedDeployment(array $env = [], ?array $log = null, ?Team $team = null): Deployment
    {
        return Deployment::factory()->for(self::application($team, $env))->create([
            'status' => DeploymentStatus::Failed,
            'log' => implode("\n", $log ?? self::DEPLOY_LOG),
            'failure_reason' => null,
            'commit_message' => 'Add the sales chart',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }

    public static function request(Model $subject, AiTask $task, array $input = [], ?Team $team = null): AiRequest
    {
        return AiRequest::factory()->create([
            'team_id' => $team?->id ?? $subject->getAttribute('team_id') ?? $subject->getAttribute('application')?->team_id,
            'task' => $task,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'input' => $input,
        ]);
    }

    public static function member(Team $team, TeamRole $role = TeamRole::Member): User
    {
        $user = User::factory()->create(['current_team_id' => $team->id]);
        $team->members()->attach($user, ['role' => $role->value, 'sees_everything' => true]);

        return $user;
    }
}

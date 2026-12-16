<?php

declare(strict_types=1);

use App\Enums\AiProviderType;
use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\AiSetting;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Team;
use App\Services\Moves\TeamExporter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

it('never shows a provider key', function () {
    $provider = AiProvider::factory()->create(['api_key' => 'sk-ant-test-1234567890abcd']);

    expect($provider->toArray())->not->toHaveKey('api_key')
        ->and($provider->key_hint)->toBe('abcd')
        ->and($provider->fresh()->api_key)->toBe('sk-ant-test-1234567890abcd')
        ->and(DB::table('ai_providers')->value('api_key'))->not->toContain('sk-ant-test');
});

it('keeps the hint of a key it was not given again, and has none for a server without a key', function () {
    $provider = AiProvider::factory()->create(['api_key' => 'sk-ant-test-1234567890abcd']);
    $provider->update(['models' => ['claude-opus-5-5']]);
    $ollama = AiProvider::factory()->ollama()->create();

    expect($provider->fresh()->key_hint)->toBe('abcd')
        ->and($ollama->key_hint)->toBeNull()
        ->and($ollama->type)->toBe(AiProviderType::Ollama)
        ->and($ollama->base_url)->toBe('http://10.0.0.12:11434');
});

it('marks a provider whose key was refused', function () {
    expect(AiProvider::factory()->create()->isRefused())->toBeFalse()
        ->and(AiProvider::factory()->refused()->create()->isRefused())->toBeTrue();
});

it('reaches a team\'s AI providers and settings', function () {
    $team = Team::factory()->create();
    $provider = AiProvider::factory()->for($team)->create();
    AiSetting::factory()->for($team)->create(['main_provider_id' => $provider->id, 'main_model' => 'claude-opus-5-5']);

    $team->refresh();

    expect($team->aiProviders->pluck('id')->all())->toBe([$provider->id])
        ->and($team->aiSetting->mainProvider->is($provider))->toBeTrue()
        ->and($team->aiSetting->smallProvider)->toBeNull()
        ->and($team->aiSetting->enabled)->toBeTrue();
});

it('finds the requests about one subject and task', function () {
    $request = AiRequest::factory()->create();
    AiRequest::factory()->create(['task' => AiTask::WriteCron, 'subject_type' => $request->subject_type, 'subject_id' => $request->subject_id]);
    AiRequest::factory()->create();

    expect(AiRequest::query()->forSubject($request->subject, AiTask::ExplainDeploy)->pluck('id')->all())->toBe([$request->id])
        ->and($request->status)->toBe(AiRequestStatus::Pending)
        ->and($request->subject)->toBeInstanceOf(Deployment::class);
});

it('leaves AI providers, settings and requests out of a team move', function () {
    $team = Team::factory()->owned()->create();
    AiProvider::factory()->for($team)->create(['api_key' => 'sk-moves-1234567890']);
    AiSetting::factory()->for($team)->create();
    AiRequest::factory()->for($team)->create();

    $payload = json_encode(app(TeamExporter::class)->payload($team, $team->owner));

    expect($payload)->not->toContain('ai_provider')
        ->not->toContain('ai_setting')
        ->not->toContain('ai_request')
        ->not->toContain('sk-moves-1234567890');
});

it('prunes requests older than 13 months and those whose subject is gone', function () {
    $this->travelTo(now()->subMonths(13)->subDay());
    AiRequest::factory()->create();
    $this->travelBack();
    $recent = AiRequest::factory()->create(['created_at' => now()->subMonths(12)]);
    $orphan = AiRequest::factory()->create();
    Deployment::query()->whereKey($orphan->subject_id)->delete();
    [$kept, $gone] = ManagedDatabase::factory()->count(2)->create()->all();
    $asked = fn(ManagedDatabase $database): AiRequest => AiRequest::factory()->create(['subject_type' => $database->getMorphClass(), 'subject_id' => $database->id, 'task' => AiTask::WriteQuery]);
    $ofKept = $asked($kept);
    $asked($gone);
    $gone->delete();

    $this->artisan('model:prune', ['--model' => [AiRequest::class]])->assertSuccessful();

    expect(AiRequest::query()->orderBy('id')->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $ofKept->id]);
});

it('prunes AI requests every day', function () {
    $event = collect(app(Schedule::class)->events())->firstWhere('description', 'coresmith:prune-ai-requests');

    expect($event)->not->toBeNull()
        ->and($event->command)->toContain('model:prune')->toContain('AiRequest')
        ->and($event->expression)->toBe('20 5 * * *');
});

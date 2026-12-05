<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\AiProviderType;
use App\Exceptions\AiProviderRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreAiProviderRequest;
use App\Http\Requests\Settings\UpdateAiProviderRequest;
use App\Models\AiProvider;
use App\Models\AiSetting;
use App\Models\Team;
use App\Services\Ai\AddressRules;
use App\Services\Ai\ProviderModels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AiProviderController extends Controller
{
    public function store(StoreAiProviderRequest $request): RedirectResponse
    {
        $team = $this->team();
        $type = AiProviderType::from((string) $request->validated('type'));
        $key = $request->filled('api_key') ? (string) $request->validated('api_key') : null;
        $url = $type->needsAddress() ? rtrim(trim((string) $request->validated('base_url')), '/') : null;
        $problem = $url === null ? null : AddressRules::problem($url);

        if ($problem !== null) {
            return back()->withErrors(['base_url' => $problem])->withInput($request->except('api_key'));
        }

        $taken = AiProvider::query()->where('team_id', $team->getKey())->where('type', $type->value)->when($url !== null, fn($query) => $query->where('base_url', $url))->exists();

        if ($taken) {
            return back()->withErrors(['type' => $url === null ? "{$type->name()} is already connected. Replace its key instead." : "Coresmith already uses the server at {$url}."])->withInput($request->except('api_key'));
        }

        try {
            $models = ProviderModels::list($type, $key, $url);
        } catch (AiProviderRefused $refused) {
            return back()->withErrors([$this->field($type, $refused) => $refused->reason()])->withInput($request->except('api_key'));
        }

        AiProvider::query()->create(['team_id' => $team->getKey(), 'type' => $type, 'api_key' => $key, 'base_url' => $url, 'models' => $models, 'checked_at' => now()]);

        $this->log($team, $request, 'ai_provider_connected', $type, $url);

        $chosen = AiSetting::query()->where('team_id', $team->getKey())->whereNotNull('main_model')->exists();

        return back()->with('success', 'Connected. ' . self::found($models) . ($chosen ? '' : ' Pick a main model below, then save.'));
    }

    public function update(UpdateAiProviderRequest $request, AiProvider $aiProvider): RedirectResponse
    {
        $team = $this->team();

        abort_unless($aiProvider->team_id === $team->getKey(), 404);

        $type = $aiProvider->type;
        $key = $request->filled('api_key') ? (string) $request->validated('api_key') : $aiProvider->api_key;
        $url = $type->needsAddress() ? rtrim(trim((string) ($request->validated('base_url') ?? $aiProvider->base_url)), '/') : null;
        $problem = $url === null ? null : AddressRules::problem($url);

        if ($problem !== null) {
            return back()->withErrors(['base_url' => $problem]);
        }

        try {
            $models = ProviderModels::list($type, $key, $url);
        } catch (AiProviderRefused $refused) {
            return back()->withErrors([$this->field($type, $refused) => $refused->reason()]);
        }

        $aiProvider->forceFill(['models' => $models, 'checked_at' => now(), 'refused_at' => null, 'base_url' => $url]);

        if ($request->filled('api_key')) {
            $aiProvider->forceFill(['api_key' => $key]);
        }

        $changed = $aiProvider->isDirty('api_key') ? 'ai_provider_key_replaced' : ($aiProvider->isDirty('base_url') ? 'ai_provider_address_changed' : null);
        $aiProvider->save();

        if ($changed !== null) {
            $this->log($team, $request, $changed, $type, $url);
        }

        return back()->with('success', 'Saved. ' . self::found($models));
    }

    public function destroy(Request $request, AiProvider $aiProvider): RedirectResponse
    {
        $team = $this->team();

        abort_unless($aiProvider->team_id === $team->getKey(), 404);
        abort_unless($request->user()->can('manageAi', $team), 403);

        $setting = AiSetting::query()->where('team_id', $team->getKey())->first();

        if ($setting !== null && $setting->main_provider_id === $aiProvider->id) {
            $setting->forceFill(['main_provider_id' => null, 'main_model' => null, 'enabled' => false]);
        }

        if ($setting !== null && $setting->small_provider_id === $aiProvider->id) {
            $setting->forceFill(['small_provider_id' => null, 'small_model' => null]);
        }

        $setting?->save();
        $aiProvider->forceFill(['api_key' => null])->save();
        $aiProvider->delete();

        $this->log($team, $request, 'ai_provider_removed', $aiProvider->type, $aiProvider->base_url);

        return back()->with('success', $aiProvider->type->needsAddress() ? 'Removed.' : "Removed. Revoke the key at {$aiProvider->type->name()} too.");
    }

    /**
     * @param  list<string>  $models
     */
    private static function found(array $models): string
    {
        return count($models) === 1 ? 'Found 1 model.' : 'Found ' . count($models) . ' models.';
    }

    private function team(): Team
    {
        $team = $this->currentTeam();

        abort_if($team === null, 404);

        return $team;
    }

    private function field(AiProviderType $type, AiProviderRefused $refused): string
    {
        return $type->needsAddress() && !$refused->isKeyRefused() && !str_starts_with($refused->reason(), 'That key') ? 'base_url' : 'api_key';
    }

    private function log(Team $team, Request $request, string $event, AiProviderType $type, ?string $url): void
    {
        activity()
            ->performedOn($team)
            ->causedBy($request->user())
            ->withProperties(array_filter(['provider' => $type->label(), 'address' => $url]))
            ->log($event);
    }
}

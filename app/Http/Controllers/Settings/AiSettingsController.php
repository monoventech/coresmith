<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAiSettingsRequest;
use App\Models\AiProvider;
use App\Models\AiSetting;
use App\Services\Ai\ModelCheck;
use App\Services\Ai\ModelLabels;
use App\Services\Panel\AiSettingsPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class AiSettingsController extends Controller
{
    public function show(Request $request, AiSettingsPresenter $presenter): Response
    {
        $team = $this->currentTeam();

        abort_if($team === null, 404);

        $this->authorize('view', $team);

        return Inertia::render('settings/Ai', ['ai' => $presenter->page($team, $request->user())]);
    }

    public function update(UpdateAiSettingsRequest $request, ModelCheck $check): RedirectResponse
    {
        $team = $this->currentTeam();

        abort_if($team === null, 404);

        $setting = AiSetting::query()->firstOrNew(['team_id' => $team->getKey()]);

        if ($request->has('main_provider_id')) {
            $main = AiProvider::query()->where('team_id', $team->getKey())->find($request->validated('main_provider_id'));
            $small = $request->filled('small_provider_id') ? AiProvider::query()->where('team_id', $team->getKey())->find($request->validated('small_provider_id')) : null;

            if ($main === null || ($request->filled('small_provider_id') && $small === null)) {
                return back()->withErrors([$main === null ? 'main_provider_id' : 'small_provider_id' => 'Pick a provider that is connected.']);
            }

            $mainModel = (string) $request->validated('main_model');
            $smallModel = $small === null ? null : (string) $request->validated('small_model');
            $problem = $check->problem($main, $mainModel);

            if ($problem !== null) {
                return back()->withErrors(['main_model' => $problem]);
            }

            if ($small !== null && $smallModel !== null && ($small->isNot($main) || $smallModel !== $mainModel) && ($problem = $check->problem($small, $smallModel)) !== null) {
                return back()->withErrors(['small_model' => $problem]);
            }

            $setting->fill([
                'main_provider_id' => $main->id,
                'main_model' => $mainModel,
                'small_provider_id' => $small?->id,
                'small_model' => $smallModel,
                'enabled' => $setting->exists && $setting->main_provider_id !== null ? (bool) $setting->enabled : true,
            ]);
        }

        if ($request->has('enabled')) {
            if ($request->boolean('enabled') && $setting->main_provider_id === null) {
                return back()->withErrors(['enabled' => 'Connect a provider and pick a main model first.']);
            }

            $setting->enabled = $request->boolean('enabled');
        }

        $setting->forceFill(['updated_by' => $request->user()->getKey()])->save();

        activity()
            ->performedOn($team)
            ->causedBy($request->user())
            ->withProperties([
                'enabled' => (bool) $setting->enabled,
                'main' => $setting->main_model === null ? null : ModelLabels::for($setting->main_model),
                'small' => $setting->small_model === null ? null : ModelLabels::for($setting->small_model),
            ])
            ->log('ai_settings_changed');

        return back()->with('success', 'Saved.');
    }
}

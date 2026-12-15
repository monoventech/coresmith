<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\CheckIn;
use App\Services\CheckIns\CheckInPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CheckInController extends Controller
{
    public const MOST = 50;

    public function store(Request $request): RedirectResponse
    {
        $team = $this->currentTeam() ?? abort(404);
        $this->authorize('create', [CheckIn::class, $team]);
        $validated = $request->validate($this->rules(), $this->messages());

        $checkIn = Cache::lock('check-ins:' . $team->getKey(), 10)->block(5, function () use ($team, $validated): CheckIn {
            if ($team->checkIns()->count() >= self::MOST) {
                throw ValidationException::withMessages(['name' => 'This team has ' . self::MOST . ' check-in links, the most it can have. Delete one first.']);
            }

            return $team->checkIns()->create([...$validated, ...CheckIn::freshToken()]);
        });

        $this->log($checkIn, 'check_in_added');

        return back()->with('success', 'Added. Copy its link to the machine.')->with('checkIn', (string) $checkIn->getKey());
    }

    public function update(Request $request, CheckIn $checkIn): RedirectResponse
    {
        $this->authorize('update', $checkIn);

        $checkIn->fill($request->validate($this->rules(), $this->messages()))->save();

        return back()->with('success', 'Saved.');
    }

    public function pause(Request $request, CheckIn $checkIn): RedirectResponse
    {
        $this->authorize('update', $checkIn);

        $paused = (bool) $request->validate(['paused' => ['required', 'boolean']])['paused'];
        $checkIn->forceFill(['paused' => $paused, 'quiet_since' => null, 'last_at' => $paused ? $checkIn->last_at : null])->save();
        $this->log($checkIn, $paused ? 'check_in_paused' : 'check_in_resumed');

        return back()->with('success', $paused ? "Paused. No emails about {$checkIn->name} until you resume it." : 'Resumed. It counts from the next call.');
    }

    public function renew(CheckIn $checkIn): RedirectResponse
    {
        $this->authorize('update', $checkIn);

        $checkIn->forceFill([...CheckIn::freshToken(), 'last_at' => null, 'quiet_since' => null])->save();
        $this->log($checkIn, 'check_in_link_replaced');

        return back()->with('success', 'New link made. The old one stopped working.')->with('checkIn', (string) $checkIn->getKey());
    }

    public function destroy(CheckIn $checkIn): RedirectResponse
    {
        $this->authorize('update', $checkIn);

        $checkIn->delete();
        $this->log($checkIn, 'check_in_deleted');

        return back()->with('success', "Deleted {$checkIn->name}. Its link no longer works.");
    }

    private function log(CheckIn $checkIn, string $event): void
    {
        activity()->performedOn($checkIn->team)->withProperties(['check_in' => $checkIn->name])->log($event);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'quiet_after_minutes' => ['required', 'integer', Rule::in(array_keys(CheckInPresenter::WAITS))],
            'only_creator' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'name.required' => 'Give it a name, such as the machine it runs on.',
            'name.max' => 'Keep the name to 60 characters.',
            'quiet_after_minutes.in' => 'Pick how long to wait.',
        ];
    }
}

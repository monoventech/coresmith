<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\TeamBilling;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class BillingController extends Controller
{
    public function show(Request $request, BillingPresenter $billing): Response|RedirectResponse
    {
        $team = $this->currentTeam();

        if ($this->startsTeamFirst($team)) {
            return to_route('start.show');
        }

        abort_if($team === null, 404);

        $checkout = $request->query('checkout');
        $choose = $request->query('plan');

        return Inertia::render('settings/Billing', $billing->page($team, $request->user(), is_string($checkout) ? $checkout : null, is_string($choose) ? $choose : null));
    }

    public function update(Request $request, PlanChanges $changes, TeamBilling $billing): HttpResponse
    {
        $team = $this->billingTeam();
        $choice = 'Choose Starter, Pro or Business.';

        $validated = $request->validate(
            [
                'plan' => ['required', 'string', Rule::in(array_map(fn(Plan $plan): string => $plan->value, Plan::purchasable()))],
                'interval' => ['nullable', 'string', Rule::enum(BillingInterval::class)],
            ],
            ['plan.required' => $choice, 'plan.string' => $choice, 'plan.in' => $choice, 'interval.enum' => 'Choose monthly or yearly billing.', 'interval.string' => 'Choose monthly or yearly billing.'],
        );

        $plan = Plan::from($validated['plan']);
        $before = $billing->status($team);
        $interval = isset($validated['interval']) ? BillingInterval::from($validated['interval']) : $before->interval;
        $url = $changes->change($team, $plan, $request->user(), $interval);

        if ($url !== null) {
            return Inertia::location($url);
        }

        return back()->with('success', match (true) {
            $interval !== $before->interval => "Saved. You're on {$plan->label()}, billed {$interval->billed()}.",
            $changes->chargesTheDifferenceNow($before, $interval) => $plan->amount($interval) > ($before->plan?->amount($interval) ?? 0)
                ? "Saved. You're on {$plan->label()} now. Stripe charged the difference for the rest of your year."
                : "Saved. You're on {$plan->label()} now. The difference for the rest of your year is credit toward your next invoices.",
            default => "Saved. You're on {$plan->label()} now. The difference is prorated on your next invoice.",
        });
    }

    public function destroy(Request $request, PlanChanges $changes): RedirectResponse
    {
        $endsAt = $changes->end($this->billingTeam(), $request->user());
        $day = $endsAt->setTimezone((string) config('app.timezone', 'UTC'))->format('M j');

        return back()->with('success', "Saved. The plan ends on {$day}. After that this team is read-only and its servers keep running.");
    }

    public function resume(Request $request, PlanChanges $changes): RedirectResponse
    {
        $changes->resume($this->billingTeam(), $request->user());

        return back()->with('success', 'Saved. The plan continues.');
    }

    public function portal(PlanChanges $changes): HttpResponse
    {
        return Inertia::location($changes->portalUrl($this->billingTeam()));
    }

    private function billingTeam(): Team
    {
        $team = $this->currentTeam();

        abort_if($team === null, 404);

        $this->authorize('manageBilling', $team);

        return $team;
    }
}

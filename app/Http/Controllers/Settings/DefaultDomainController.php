<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\CheckDefaultDomain;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomains;
use App\Services\Address\DomainClaims;
use App\Services\Address\PublicSuffix;
use App\Services\SafeName;
use App\Services\Teams\TeamContext;
use App\Services\Teams\TeamUrls;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class DefaultDomainController extends Controller
{
    public function update(Request $request, TeamContext $context, DomainClaims $claims, PublicSuffix $suffixes, TeamUrls $urls): RedirectResponse
    {
        $team = $context->teamOrFail();
        $this->authorize('update', $team);

        $request->merge(['domain' => strtolower(trim(trim((string) $request->input('domain')), '.'))]);

        $domain = (string) $request->validate([
            'domain' => ['nullable', 'string', 'max:200', 'regex:' . SafeName::DOMAIN_PATTERN, 'not_regex:/^\*/', function (string $attribute, mixed $value, Closure $fail) use ($claims, $suffixes, $urls): void {
                $main = strtolower($urls->mainHost());

                if ($suffixes->registrable((string) $value) === null) {
                    $fail("{$value} is a domain ending anyone can register under, like com or co.uk. Use a domain you own, like apps.example.com.");
                } elseif ($value === $main || $claims->byCoresmith([(string) $value]) !== []) {
                    $fail("Coresmith answers at {$value} itself. Use a domain apart from Coresmith's own address.");
                } elseif (DefaultAddress::under((string) $value, $main)) {
                    $fail("{$value} is under Coresmith's own address, {$main}. Use a domain apart from it.");
                }
            }],
        ], [
            'domain.regex' => "That doesn't look like a domain. Try apps.example.com.",
            'domain.not_regex' => "Leave out the *. at the start. Coresmith puts each app's name in front of the domain.",
        ])['domain'];

        $previous = $team->app_domain;
        $domain = DefaultDomains::normalize($domain);

        if ($previous !== $domain) {
            $team->forceFill(['app_domain' => $domain])->save();
            activity()->performedOn($team)->causedBy($request->user())->withProperties(['from' => $previous, 'to' => $domain])->log('default_domain_changed');
        }

        if ($domain === null) {
            Cache::forget(CheckDefaultDomain::cacheKey($team));

            return back()->with('success', 'Saved.');
        }

        CheckDefaultDomain::start($team);

        return back()->with('success', 'Saved. Checking each server now.');
    }

    public function check(TeamContext $context, DefaultDomains $domains): RedirectResponse
    {
        $team = $context->teamOrFail();
        $this->authorize('update', $team);
        abort_if($domains->for($team) === null, 404);

        CheckDefaultDomain::start($team);

        return back()->with('success', 'Checking each server now.');
    }
}

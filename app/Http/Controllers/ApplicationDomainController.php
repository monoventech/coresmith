<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Edition;
use App\Jobs\ReleaseDefaultAddress;
use App\Jobs\SecureAppDomains;
use App\Jobs\SyncApplicationRoute;
use App\Models\Application;
use App\Models\Server;
use App\Rules\DomainAvailable;
use App\Services\Address\AppAddressNames;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomainCheck;
use App\Services\Address\DefaultDomains;
use App\Services\Address\DomainRouting;
use App\Services\Address\DomainTwins;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;

final class ApplicationDomainController extends Controller
{
    public function destroy(Request $request, Server $server, Application $application, DomainRouting $routing): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->server_id === $server->id, 404);

        $domain = (string) DomainAvailable::normalize($request->validate(['domain' => ['required', 'string', 'max:253']])['domain']);
        $before = $application->allDomains();

        if (!in_array($domain, array_map(strtolower(...), $before), true)) {
            throw ValidationException::withMessages(['domain' => "{$application->name} doesn't answer at {$domain}."]);
        }

        [$primary, $others] = DefaultAddress::without($application, $domain);
        $default = strcasecmp($domain, (string) $application->default_domain) === 0;
        $off = array_values(array_diff(array_map(strtolower(...), (array) $application->twins_off), [$domain]));

        $application->forceFill([
            'domain' => $primary,
            'additional_domains' => $others === [] ? null : $others,
            'twins_off' => $off === [] ? null : $off,
            ...($default ? ['default_domain' => null, 'default_domain_off' => true] : []),
        ])->save();

        if ($default) {
            ReleaseDefaultAddress::dispatch($domain);
        }

        activity()->performedOn($application)->causedBy($request->user())->withProperties(['domain' => $domain])->log('domain_removed');
        $routing->changed($application, $before, $application->allDomains());

        return back()->with('success', "Removed {$domain}.");
    }

    public function redirect(Request $request, Server $server, Application $application, DomainTwins $twins): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->server_id === $server->id, 404);

        $domain = $this->ownDomain($request, $application);
        $twin = array_search($domain, $twins->offers($application), true);

        if ($twin === false) {
            throw ValidationException::withMessages(['domain' => "There's no address free to redirect to {$domain}."]);
        }

        $off = array_values(array_diff(array_map(strtolower(...), (array) $application->twins_off), [$domain]));
        $application->forceFill(['twins_off' => $off === [] ? null : $off])->save();
        activity()->performedOn($application)->causedBy($request->user())->withProperties(['domain' => $domain, 'twin' => $twin])->log('domain_redirect_added');

        if ($application->current_release !== null) {
            Bus::chain([new SyncApplicationRoute($application), new SecureAppDomains($application)])->dispatch();
        }

        return back()->with('success', "{$twin} now redirects to {$domain}.");
    }

    public function unredirect(Request $request, Server $server, Application $application, DomainTwins $twins): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->server_id === $server->id, 404);

        $domain = $this->ownDomain($request, $application);
        $twin = array_search($domain, $twins->for($application), true);

        if ($twin === false) {
            throw ValidationException::withMessages(['domain' => "Nothing redirects to {$domain}."]);
        }

        $application->forceFill(['twins_off' => array_values(array_unique([...array_map(strtolower(...), (array) $application->twins_off), $domain]))])->save();
        activity()->performedOn($application)->causedBy($request->user())->withProperties(['domain' => $domain, 'twin' => $twin])->log('domain_redirect_removed');

        if ($application->current_release !== null) {
            SyncApplicationRoute::dispatch($application);
        }

        return back()->with('success', "{$twin} no longer redirects to {$domain}.");
    }

    public function restore(Request $request, Server $server, Application $application, DefaultAddress $addresses, DefaultDomains $domains, DefaultDomainCheck $check, DomainRouting $routing): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->server_id === $server->id, 404);

        $domain = $domains->for($application->team);
        abort_if($domain === null || $application->default_domain !== null, 404);

        $before = $application->allDomains();
        $application->forceFill(['default_domain_off' => false])->save();
        $given = $addresses->ensure($application);

        if ($given === null) {
            return back()->with('error', "Coresmith couldn't give {$application->name} an address on {$domain}. " . self::stillNeeds($application, $server, $domain, $domains, $check, $addresses));
        }

        $routing->changed($application, $before, $application->allDomains());

        return back()->with('success', "Added {$given}.");
    }

    public function update(Request $request, Server $server, Application $application, DefaultAddress $addresses, DefaultDomains $domains, DefaultDomainCheck $check, AppAddressNames $names, DomainRouting $routing): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->server_id === $server->id, 404);

        $domain = $domains->for($application->team);
        abort_if($domain === null, 404);

        $label = strtolower((string) $request->validate(['label' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/i']], [
            'label.required' => "Type the name you want before .{$domain}.",
            'label.max' => 'Keep it to 63 characters or fewer.',
            'label.regex' => 'Use letters, numbers and dashes, and start and end with a letter or number.',
        ])['label']);
        $host = "{$label}.{$domain}";

        if (strcasecmp($host, (string) $application->default_domain) === 0) {
            return back()->with('success', "{$application->name} already answers at {$host}.");
        }

        if ($names->refused($label)) {
            throw ValidationException::withMessages(['label' => "{$label} is reserved. Pick another name."]);
        }

        if ($addresses->holds($host, $application->team_id, $application->getKey()) || $addresses->inUseElsewhere($application->team, $host, $domain)) {
            throw ValidationException::withMessages(['label' => "{$host} is taken. Pick another name."]);
        }

        $before = $application->allDomains();
        $previous = ['address_label' => $application->address_label, 'default_domain_off' => $application->default_domain_off];
        $application->forceFill(['address_label' => $label === AppAddressNames::label((string) $application->name) ? null : $label, 'default_domain_off' => false])->save();
        $given = $addresses->move($application, $domain, $label);

        if ($given === null) {
            $application->refresh()->forceFill($previous)->save();

            return back()->with('error', "Coresmith couldn't give {$application->name} {$host}. " . self::stillNeeds($application, $server, $domain, $domains, $check, $addresses));
        }

        $routing->changed($application, $before, $application->allDomains());

        return back()->with('success', "Saved. {$application->name} now answers at {$given}.");
    }

    private static function stillNeeds(Application $application, Server $server, string $domain, DefaultDomains $domains, DefaultDomainCheck $check, DefaultAddress $addresses): string
    {
        $label = AppAddressNames::wanted($application);

        if ($label !== '' && $addresses->inUseElsewhere($application->team, "{$label}.{$domain}", $domain)) {
            return "{$label}.{$domain} is taken. Rename the app to give it one.";
        }

        if (Edition::current()->isSelfHosted()) {
            return "Settings, General shows what {$server->name} still needs.";
        }

        $reading = $domains->zone($domain) === null ? null : $check->server($server, $domain);

        return match (true) {
            $reading === null => 'Try again later.',
            $reading->usable => 'Reload the page to see why.',
            default => $reading->lines[0] ?? 'Try again later.',
        };
    }

    private function ownDomain(Request $request, Application $application): string
    {
        $domain = (string) DomainAvailable::normalize($request->validate(['domain' => ['required', 'string', 'max:253']])['domain']);

        if (!in_array($domain, array_map(strtolower(...), $application->allDomains()), true)) {
            throw ValidationException::withMessages(['domain' => "{$application->name} doesn't answer at {$domain}."]);
        }

        return $domain;
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Rules;

use App\Models\Application;
use App\Models\Team;
use App\Services\Address\AppAddressNames;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomains;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final readonly class AppAddressName implements ValidationRule
{
    public function __construct(private ?Team $team, private ?Application $application = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || $this->team === null || $this->application?->default_domain_off) {
            return;
        }

        $domain = app(DefaultDomains::class)->configured($this->team);
        $label = AppAddressNames::label($value);

        if ($domain === null || ($this->application !== null && $label === AppAddressNames::label((string) $this->application->name))) {
            return;
        }

        if ($label === '') {
            $fail("Use a letter or number in the name. It becomes the app's address on {$domain}.");

            return;
        }

        $host = "{$label}.{$domain}";

        if (strlen($host) > 253 || app(AppAddressNames::class)->refused($label)) {
            $fail("{$host} isn't available. Pick another name.");
        } elseif (app(DefaultAddress::class)->holds($host, $this->team->getKey(), $this->application?->getKey()) || $this->namedAlike($label) || app(DefaultAddress::class)->inUseElsewhere($this->team, $host, $domain)) {
            $fail("{$host} is taken. Pick another name.");
        }
    }

    private function namedAlike(string $label): bool
    {
        return Application::query()
            ->where('team_id', $this->team?->getKey())
            ->whereHas('server')
            ->when($this->application !== null, fn($query) => $query->whereKeyNot($this->application?->getKey()))
            ->where('default_domain_off', false)
            ->pluck('name')
            ->contains(fn(mixed $name): bool => AppAddressNames::label((string) $name) === $label);
    }
}

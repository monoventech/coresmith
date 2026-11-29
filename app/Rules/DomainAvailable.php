<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Rules;

use App\Enums\Edition;
use App\Models\Application;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomains;
use App\Services\Address\DomainClaims;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;

final readonly class DomainAvailable implements ValidationRule
{
    public function __construct(private Application $application) {}

    public static function normalize(mixed $domain): mixed
    {
        return is_string($domain) ? strtolower(rtrim(trim($domain), '.')) : $domain;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || $value === '' || in_array($value, array_map(strtolower(...), $this->application->allDomains()), true)) {
            return;
        }

        $claims = app(DomainClaims::class);
        $cloudDomain = Edition::current()->isCloud() ? app(DefaultDomains::class)->for(null) : null;

        if ($claims->byCoresmith([$value]) !== []) {
            $fail("Coresmith uses {$value} for its own address. Pick another domain.");
        } elseif ($cloudDomain !== null && ($value === $cloudDomain || DefaultAddress::under($value, $cloudDomain))) {
            $fail("Addresses on {$cloudDomain} come from the app's name, and every app gets one. Add a domain you own instead.");
        } elseif ($claims->byApps($this->application, [$value]) !== [] || $this->heldElsewhere($value)) {
            $fail("Another app already uses {$value}. Remove it from that app first, or pick another domain.");
        }
    }

    private function heldElsewhere(string $value): bool
    {
        return Application::withTrashed()
            ->where('default_domain', $value)
            ->when($this->application->exists, fn(Builder $query) => $query->whereKeyNot($this->application->getKey()))
            ->exists();
    }
}

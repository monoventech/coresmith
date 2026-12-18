<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum Plan: string
{
    case Trial = 'trial';
    case Starter = 'starter';
    case Pro = 'pro';
    case Business = 'business';
    case SelfHosted = 'self-hosted';

    /**
     * @return list<self>
     */
    public static function purchasable(): array
    {
        return [self::Starter, self::Pro, self::Business];
    }

    public static function fromPriceId(?string $price): ?self
    {
        return self::lookup($price)[0] ?? null;
    }

    public static function intervalOf(?string $price): ?BillingInterval
    {
        return self::lookup($price)[1] ?? null;
    }

    public function label(): string
    {
        return match ($this) {
            self::Trial => 'Trial',
            self::Starter => 'Starter',
            self::Pro => 'Pro',
            self::Business => 'Business',
            self::SelfHosted => 'Self-hosted',
        };
    }

    public function amount(BillingInterval $interval = BillingInterval::Monthly): int
    {
        return $this->isPurchasable() ? (int) config($this->setting($interval) . '.amount', 0) : 0;
    }

    /**
     * @return list<string>
     */
    public function priceIds(BillingInterval $interval = BillingInterval::Monthly): array
    {
        if (!$this->isPurchasable()) {
            return [];
        }

        $prices = config($this->setting($interval) . '.prices');

        return array_values(array_filter(
            array_map('trim', explode(',', is_string($prices) ? $prices : '')),
            fn(string $price): bool => $price !== '',
        ));
    }

    public function checkoutPrice(BillingInterval $interval = BillingInterval::Monthly): ?string
    {
        return $this->priceIds($interval)[0] ?? null;
    }

    public function serverLimit(): ?int
    {
        return match ($this) {
            self::Trial => 1,
            self::Starter => 3,
            default => null,
        };
    }

    public function memberLimit(): ?int
    {
        return $this === self::Starter ? 1 : null;
    }

    public function includes(PlanFeature $feature): bool
    {
        return match ($this) {
            self::SelfHosted, self::Business => true,
            self::Pro, self::Trial => in_array($feature, [PlanFeature::TeamRoles, PlanFeature::Monitors, PlanFeature::AiHelp, PlanFeature::Agents, PlanFeature::OffsiteBackups, PlanFeature::TestCopies], true),
            self::Starter => false,
        };
    }

    public function summary(?string $price = null, ?int $answers = null, BillingInterval $interval = BillingInterval::Monthly): string
    {
        $price ??= '$' . $this->amount($interval);
        $per = $interval->per();
        $ai = $answers !== null && $answers > 0 ? ' · ' . number_format($answers) . ' AI answers a month' : '';

        return match ($this) {
            self::Starter => "{$price} {$per} · {$this->serverLimit()} servers · one person",
            self::Pro => "{$price} {$per} · unlimited servers · teammates and roles{$ai} · your own alert limits · nightly backups to S3 · ready-made AI agents · test copies of databases",
            self::Business => "{$price} {$per} · everything in Pro · single sign-on · hourly backups to S3 · databases back to any minute · a replica that can take over{$ai}",
            self::SelfHosted => 'On your own server · you install, update and back it up',
            self::Trial => 'Pro features on ' . $this->serverLimit() . ' server for ' . (int) config('coresmith.billing.trial_days', 14) . ' days',
        };
    }

    /**
     * @return array{0: self, 1: BillingInterval}|array{}
     */
    private static function lookup(?string $price): array
    {
        if ($price === null || $price === '') {
            return [];
        }

        foreach (self::purchasable() as $plan) {
            foreach (BillingInterval::cases() as $interval) {
                if (in_array($price, $plan->priceIds($interval), true)) {
                    return [$plan, $interval];
                }
            }
        }

        return [];
    }

    private function setting(BillingInterval $interval): string
    {
        return "coresmith.billing.plans.{$this->value}" . ($interval === BillingInterval::Yearly ? '.yearly' : '');
    }

    private function isPurchasable(): bool
    {
        return in_array($this, self::purchasable(), true);
    }
}

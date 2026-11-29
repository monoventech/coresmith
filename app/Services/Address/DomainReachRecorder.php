<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

use App\Events\FleetChanged;
use App\Models\Application;
use Throwable;

final readonly class DomainReachRecorder
{
    public function __construct(private AppDomainReach $reach, private DomainTwins $twins) {}

    /**
     * @return array<string, array{ready: bool|null, problems: list<string>, notes: list<string>, records: list<array<string, mixed>>, checked_at: string}>
     */
    public function record(Application $application): array
    {
        $checked = now()->toIso8601String();

        try {
            $readings = array_map(fn(ReachReport $report): array => [
                'ready' => $report->ready,
                'problems' => $report->problems,
                'notes' => $report->notes,
                'records' => $report->records,
                'checked_at' => $checked,
            ], $this->reach->check($application));
        } catch (Throwable) {
            $server = $application->server->name ?? 'its server';
            $readings = [];

            foreach ([...$application->allDomains(), ...array_keys($this->twins->for($application))] as $domain) {
                $readings[$domain] = [
                    'ready' => null,
                    'problems' => [],
                    'notes' => ["Coresmith couldn't reach {$server} to check {$domain}. It checks again after the next deploy, or when you press Check again."],
                    'records' => [],
                    'checked_at' => $checked,
                ];
            }
        }

        $application->forceFill(['domain_reach' => $readings])->save();
        FleetChanged::forApplication($application);

        return $readings;
    }
}

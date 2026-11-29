<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Application;
use App\Services\Address\CloudflareDns;
use App\Services\Address\DefaultDomains;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ReleaseDefaultAddress implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $host)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(DefaultDomains $domains, CloudflareDns $dns): void
    {
        $token = $domains->token();

        if ($token === null || Application::query()->where('default_domain', $this->host)->exists()) {
            return;
        }

        $zone = $dns->zone($token, $this->host);

        if ($zone !== null) {
            $dns->forget($token, $zone['id'], $this->host);
        }
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

use App\Jobs\SecureAppDomains;
use App\Jobs\SyncApplicationRoute;
use App\Models\Application;
use Illuminate\Support\Facades\Bus;

final readonly class DomainRouting
{
    public function __construct(private DomainTwins $twins) {}

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    public function changed(Application $application, array $before, array $after): void
    {
        $taking = $this->twins->owners(array_values(array_diff($after, $before)), $application);
        $freeing = $this->twins->owners(array_values(array_diff($before, $after)), $application);
        $here = fn(Application $other): bool => $other->server_id === $application->server_id;
        $sync = fn(Application $other): SyncApplicationRoute => new SyncApplicationRoute($other);
        $own = $application->current_release === null ? [] : [
            new SyncApplicationRoute($application, unroute: $after === []),
            ...(array_diff($after, $before) === [] ? [] : [new SecureAppDomains($application)]),
        ];

        $chain = [...$taking->filter($here)->map($sync)->values()->all(), ...$own, ...$freeing->filter($here)->map($sync)->values()->all()];

        if ($chain !== []) {
            Bus::chain($chain)->dispatch();
        }

        $taking->merge($freeing)->reject($here)->each(fn(Application $other) => SyncApplicationRoute::dispatch($other));
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Services\Panel\LiveConnections;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\OtherDeviceLogout;

final class CloseLiveConnections
{
    public function __construct(private readonly LiveConnections $connections) {}

    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            $this->connections->close($event->user);
        }
    }

    public function handleOtherDeviceLogout(OtherDeviceLogout $event): void
    {
        if ($event->user instanceof User) {
            $this->connections->close($event->user);
        }
    }
}

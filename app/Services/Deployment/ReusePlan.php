<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

final readonly class ReusePlan
{
    /**
     * @param  list<string>  $steps
     * @param  list<string>  $copies
     * @param  list<string>  $messages
     */
    public function __construct(public array $steps, public array $copies, public string $cleanup, public array $messages) {}
}

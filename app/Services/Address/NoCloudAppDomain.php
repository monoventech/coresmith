<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

final class NoCloudAppDomain implements CloudAppDomain
{
    public function domain(): ?string
    {
        return null;
    }

    public function token(): ?string
    {
        return null;
    }
}

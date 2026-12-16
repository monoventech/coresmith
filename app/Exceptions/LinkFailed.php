<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Server;
use App\Models\ServerLink;
use App\Services\Links\LinkAddresses;
use RuntimeException;

final class LinkFailed extends RuntimeException
{
    public static function unmet(Server $databases, Server $apps): self
    {
        return new self("{$apps->name} and {$databases->name} can't reach each other" . (LinkAddresses::apart($databases, $apps)
            ? ', because one has only IPv4 and the other only IPv6. Give one of them both, then try again.'
            : '. Allow UDP ' . ServerLink::PORT . " into one of them in your provider's firewall, then try again."));
    }

    public static function shut(Server $databases, Server $apps, int $port): self
    {
        return new self("{$apps->name} reaches {$databases->name}, but not its port {$port}. Try again, and check the firewall on {$databases->name} if it keeps happening.");
    }
}

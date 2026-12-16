<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Models\Server;
use App\Services\Runtime\BuildDependencies;
use App\Services\Server\BasePackages;
use App\Services\Server\PackageNames;

require __DIR__ . '/../../vendor/autoload.php';

[, $os, $version] = $argv;
$server = (new Server)->setRawAttributes(['os_name' => $os, 'os_version' => $version]);
$databases = in_array($os, ['ubuntu', 'debian'], true) ? ['mysql-server', 'postgresql', 'redis-server'] : ['mysql-server', 'postgresql-server', 'postgresql-contrib', 'redis'];

echo BasePackages::repositories($server) ?? 'true', PHP_EOL;
echo implode(PHP_EOL, array_unique([
    ...BasePackages::for($server),
    ...BuildDependencies::for('php', $os),
    ...BuildDependencies::for('ruby', $os),
    ...BuildDependencies::for('nodejs', $os),
    ...array_map(fn(string $package): string => (string) PackageNames::on($server, $package), $databases),
    'fail2ban',
])), PHP_EOL;

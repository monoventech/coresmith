<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Services\SSH\SSHConnection;

interface EngineUpgrader
{
    public function prepare(SSHConnection $connection, int $from, int $to): void;

    public function upgrade(SSHConnection $connection, int $from, int $to): string;

    public function goBack(SSHConnection $connection, int $now, int $back): string;

    public function forget(SSHConnection $connection, int $old): void;

    public function label(int $major): string;
}

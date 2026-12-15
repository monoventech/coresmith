<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class OffsiteCleanupFailed extends RuntimeException
{
    public static function refused(?string $reason): self
    {
        return new self("The bucket didn't let Coresmith delete old backups" . ($reason === null || trim($reason) === '' ? '' : ': ' . rtrim(trim($reason), '.')) . '. Allow its access key s3:DeleteObject, or keep every backup and set a lifecycle rule on the bucket.');
    }

    public static function unreachable(): self
    {
        return new self("Coresmith couldn't reach the bucket to delete old backups. It tries again after the next backup.");
    }
}

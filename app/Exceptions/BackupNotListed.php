<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use App\Services\Database\BackupListing;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\RedirectResponse;
use RuntimeException;

final class BackupNotListed extends RuntimeException implements ShouldntReport
{
    public static function in(BackupListing $listing, ?string $missing = null): self
    {
        return new self($listing->serverError !== null
            ? "{$listing->serverError} Check it's online, then try again."
            : $listing->s3Error ?? $missing ?? "That backup isn't there anymore. Pick another one.");
    }

    public function render(): RedirectResponse
    {
        return back()->with('error', $this->getMessage());
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Service;

use App\Models\Service;

final class UpdateServiceRequest extends ServiceRequest
{
    public function authorize(): bool
    {
        $service = $this->route('service');

        return $service instanceof Service && $this->user()->can('update', $service);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $service = $this->route('service');

        return $service instanceof Service ? $this->settings($service->server, false, $service->memory_mb) : abort(404);
    }
}

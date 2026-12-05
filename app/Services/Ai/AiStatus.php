<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiOffReason;
use Carbon\CarbonImmutable;

final readonly class AiStatus
{
    private function __construct(
        public ?AiOffReason $off,
        public ?string $provider = null,
        public ?int $used = null,
        public ?int $limit = null,
        public ?CarbonImmutable $resetsAt = null,
    ) {}

    public static function on(): self
    {
        return new self(null);
    }

    public static function off(AiOffReason $reason, ?string $provider = null): self
    {
        return new self($reason, $provider);
    }

    public function isOn(): bool
    {
        return $this->off === null;
    }

    public function withAllowance(int $used, int $limit, CarbonImmutable $resetsAt): self
    {
        return new self($this->off, $this->provider, $used, $limit, $resetsAt);
    }

    /**
     * @return array{on: bool, off: ?string, provider: ?string, used: ?int, limit: ?int, resets_at: ?string}
     */
    public function toArray(): array
    {
        return [
            'on' => $this->isOn(),
            'off' => $this->off?->value,
            'provider' => $this->provider,
            'used' => $this->used,
            'limit' => $this->limit,
            'resets_at' => $this->resetsAt?->toIso8601String(),
        ];
    }
}

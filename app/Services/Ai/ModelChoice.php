<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use Illuminate\Support\Str;
use JsonSerializable;
use LogicException;
use SensitiveParameter;

final class ModelChoice implements JsonSerializable
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly string $driver,
        #[SensitiveParameter] private readonly ?string $key,
        public readonly ?string $url,
        public readonly string $model,
        public readonly string $label,
        public readonly array $options = [],
        public readonly string $ref = '',
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function providerConfig(): array
    {
        return array_filter([
            'name' => 'coresmith-ai-' . Str::lower((string) Str::ulid()),
            'driver' => $this->driver,
            'key' => $this->key,
            'url' => $this->url,
            'store' => $this->driver === 'openai' ? false : null,
        ], fn(mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['driver' => $this->driver, 'url' => $this->url, 'model' => $this->model, 'label' => $this->label, 'ref' => $this->ref];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A model choice holds a provider key, so it is never serialized.');
    }
}

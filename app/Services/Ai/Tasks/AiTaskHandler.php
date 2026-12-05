<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai\Tasks;

use App\Models\AiRequest;
use App\Services\Ai\Brief;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

interface AiTaskHandler
{
    public function brief(AiRequest $request): Brief;

    public function instructions(): string;

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array;

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>|null
     */
    public function check(array $answer, Brief $brief): ?array;
}

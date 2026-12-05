<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

final class CheckAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): string
    {
        return 'Coresmith is checking that this model answers. Answer with the word ok.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['answer' => $schema->string()->required()];
    }

    public function maxTokens(): int
    {
        return 16;
    }
}

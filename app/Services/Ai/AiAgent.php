<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiTask;
use App\Services\Ai\Tasks\AiTaskHandler;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

final class AiAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function __construct(private readonly AiTaskHandler $handler, private readonly AiTask $task) {}

    public function instructions(): string
    {
        return $this->handler->instructions();
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->handler->schema($schema);
    }

    public function maxTokens(): int
    {
        return $this->task->maxOutputTokens();
    }
}

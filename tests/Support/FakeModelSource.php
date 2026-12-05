<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\AiTask;
use App\Models\Team;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelChoice;
use App\Services\Ai\ModelSource;

final class FakeModelSource implements ModelSource
{
    /** @var list<string> */
    public array $refused = [];

    /** @var list<list<string>> */
    public array $avoided = [];

    /**
     * @param  list<ModelChoice>  $choices
     */
    public function __construct(public array $choices = [], public ?AiStatus $status = null) {}

    public static function with(string ...$models): self
    {
        return new self(array_map(fn(string $model): ModelChoice => new ModelChoice('anthropic', 'sk-ant-fake-key-123456', null, $model, ucfirst($model), ref: "ref-{$model}"), $models));
    }

    public function status(Team $team): AiStatus
    {
        return $this->status ?? AiStatus::on();
    }

    public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array
    {
        $this->avoided[] = $avoid;

        return array_values(array_filter($this->choices, fn(ModelChoice $choice): bool => !in_array($choice->ref, $avoid, true)));
    }

    public function refused(ModelChoice $choice): void
    {
        $this->refused[] = $choice->ref;
    }
}

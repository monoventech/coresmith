<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\AiProviderType;
use App\Models\AiProvider;
use App\Models\AiSetting;
use App\Models\Team;

final class AiFixtures
{
    public static function team(string $type = 'anthropic', string $main = 'claude-opus-5-5', ?string $small = null, bool $enabled = true, array $provider = []): Team
    {
        $team = Team::factory()->owned()->create();
        $connected = AiProvider::factory()->for($team)->create([
            'type' => $type,
            'models' => array_values(array_filter([$main, $small])),
            ...(AiProviderType::from($type)->needsAddress() ? ['api_key' => null, 'base_url' => 'http://10.0.0.12:11434'] : []),
            ...$provider,
        ]);

        AiSetting::factory()->for($team)->create([
            'enabled' => $enabled,
            'main_provider_id' => $connected->id,
            'main_model' => $main,
            'small_provider_id' => $small === null ? null : $connected->id,
            'small_model' => $small,
        ]);

        return $team->fresh();
    }
}

<?php

declare(strict_types=1);

use App\Enums\Ability;
use App\Enums\TeamRole;

it('gives only owners ManageAi', function () {
    expect(Ability::ManageAi->value)->toBe('ai.manage')
        ->and(TeamRole::Owner->can(Ability::ManageAi))->toBeTrue()
        ->and(TeamRole::Admin->can(Ability::ManageAi))->toBeFalse()
        ->and(TeamRole::Developer->can(Ability::ManageAi))->toBeFalse()
        ->and(TeamRole::Member->can(Ability::ManageAi))->toBeFalse();
});

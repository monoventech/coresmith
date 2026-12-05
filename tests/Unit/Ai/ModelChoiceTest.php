<?php

declare(strict_types=1);

use App\Services\Ai\ModelChoice;

it('keeps the key out of dumps and serialization', function () {
    $choice = new ModelChoice('anthropic', 'sk-secret-value', null, 'claude-opus-5-5', 'Claude Opus 5.5');

    ob_start();
    var_dump($choice);
    $dumped = (string) ob_get_clean();

    expect(print_r($choice, true))->not->toContain('sk-secret-value')
        ->and($dumped)->not->toContain('sk-secret-value')
        ->and(json_encode($choice))->not->toContain('sk-secret-value')
        ->and(fn() => serialize($choice))->toThrow(LogicException::class)
        ->and($choice->providerConfig()['key'])->toBe('sk-secret-value');
});

it('builds a provider name with nothing of the key in it', function () {
    $config = (new ModelChoice('anthropic', 'sk-secret-value', null, 'claude-opus-5-5', 'Claude Opus 5.5'))->providerConfig();

    expect($config['name'])->toStartWith('coresmith-ai-')
        ->and($config['name'])->not->toContain(md5('sk-secret-value'));
});

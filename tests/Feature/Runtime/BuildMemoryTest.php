<?php

declare(strict_types=1);

use App\Exceptions\SSHCommandFailedException;
use App\Models\Server;
use App\Services\Runtime\AsdfManager;
use App\Services\Runtime\BuildMemory;
use App\Services\SSH\SSHConnection;
use Tests\Support\FakeSSHTransport;

function buildMemoryInstall(FakeSSHTransport $transport, string $runtime = 'php', string $version = '8.6.0'): array
{
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $notes = [];
    $failure = null;

    try {
        (new AsdfManager)->install((new SSHConnection($server, $transport))->connect(), $server, $runtime, $version, function (string $note) use (&$notes): void {
            $notes[] = $note;
        });
    } catch (SSHCommandFailedException $exception) {
        $failure = $exception;
    }

    return [$notes, $failure, $transport->commands()];
}

/**
 * @param  list<string>  $commands
 * @return list<string>
 */
function buildMemorySteps(array $commands): array
{
    return array_values(array_filter(array_map(fn(string $command): ?string => match (true) {
        str_contains($command, 'MemAvailable') => 'add',
        str_contains($command, 'asdf install') => 'compile',
        str_contains($command, 'swapoff ' . BuildMemory::FILE . ' && rm -f ' . BuildMemory::FILE) => 'remove',
        default => null,
    }, $commands)));
}

test('a server short of memory gets swap while PHP compiles, says so in the log, and loses it afterwards', function () {
    [$notes, $failure, $commands] = buildMemoryInstall((new FakeSSHTransport)->respondTo('MemAvailable', "coresmith-build-swap 1126\n"));

    expect($failure)->toBeNull()
        ->and(buildMemorySteps($commands))->toBe(['add', 'compile', 'remove'])
        ->and($notes)->toBe(['memory: this server has 1.1 GB free, so Coresmith adds 2 GB of swap until this is compiled']);
});

test('the swap goes even when the build fails', function () {
    [, $failure, $commands] = buildMemoryInstall((new FakeSSHTransport)
        ->respondTo('MemAvailable', "coresmith-build-swap 612\n")
        ->respondTo('asdf install', 'configure: error: no acceptable C compiler found', 1));

    expect($failure)->toBeInstanceOf(SSHCommandFailedException::class)
        ->and(buildMemorySteps($commands))->toBe(['add', 'compile', 'remove']);
});

test('a server with enough memory, too little disk or no right to swap builds as before', function (string $output, int $status) {
    [$notes, $failure, $commands] = buildMemoryInstall((new FakeSSHTransport)->respondTo('MemAvailable', $output, $status));

    expect($failure)->toBeNull()
        ->and($notes)->toBe([])
        ->and(buildMemorySteps($commands))->toBe(['add', 'compile']);
})->with(['nothing said' => ['', 0], 'the check failed' => ['awk: not found', 127]]);

test('a runtime that is downloaded needs no swap', function () {
    [, , $commands] = buildMemoryInstall(new FakeSSHTransport, 'nodejs', '24.21.0');

    expect(buildMemorySteps($commands))->toBe(['compile']);
});

test('a compiler stopped for memory is told apart from one that failed', function (string $output, bool $ranOut) {
    expect(BuildMemory::ranOut($output))->toBe($ranOut);
})->with([
    ["cc: fatal error: Killed signal terminated program cc1\ncompilation terminated.", true],
    ['c++: internal compiler error: Killed (program cc1plus)', true],
    ['virtual memory exhausted: Cannot allocate memory', true],
    ['configure: error: Package requirements (oniguruma) were not met', false],
    ['make: *** [Makefile:3541: Zend/zend_execute.lo] Error 1', false],
]);

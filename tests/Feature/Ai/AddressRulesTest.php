<?php

declare(strict_types=1);

use App\Exceptions\AiProviderRefused;
use App\Services\Ai\AddressRules;
use App\Services\Network\AddressResolver;

it('allows loopback and private addresses but refuses metadata, other schemes and credentials in the URL', function (string $url, bool $allowed) {
    expect(AddressRules::problem($url) === null)->toBe($allowed);
})->with([
    ['http://127.0.0.1:11434', true],
    ['http://10.0.0.12:11434', true],
    ['https://models.example.test/v1', true],
    ['http://[::1]:11434', true],
    ['http://169.254.169.254/latest', false],
    ['http://[fd00:ec2::254]/', false],
    ['http://metadata.google.internal/', false],
    ['http://100.100.100.200/', false],
    ['file:///etc/passwd', false],
    ['ftp://10.0.0.12/', false],
    ['http://user:pass@10.0.0.12/', false],
    ['not an address', false],
    ['http://metadata.google.internal./', false],
    ['http://[::ffff:169.254.169.254]/', false],
    ['http://[::ffff:a9fe:a9fe]/', false],
    ['http://2852039166/', false],
    ['http://0xa9fea9fe/', false],
    ['http://0251.0376.0251.0376/', false],
]);

it('pins a checked name to the addresses it resolved to and never follows a redirect', function () {
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return $host === 'models.example.invalid' ? ['10.0.0.12', 'fd12::7'] : [];
        }
    });

    expect(AddressRules::pin('http://models.example.invalid:8000/v1'))
        ->toBe(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ['models.example.invalid:8000:10.0.0.12,[fd12::7]']]])
        ->and(AddressRules::pin('http://10.0.0.12:11434'))->toBe(['allow_redirects' => false]);
});

it('refuses to pin an address it would refuse', function () {
    expect(fn() => AddressRules::pin('http://169.254.169.254/'))->toThrow(AiProviderRefused::class);
});

it('refuses a name that resolves to a metadata address', function () {
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return $host === 'sneaky.example.invalid' ? ['169.254.169.254'] : [];
        }
    });

    expect(AddressRules::problem('http://sneaky.example.invalid:11434'))
        ->toBe("That address belongs to your cloud provider's internal services. Use your model server's address.")
        ->and(AddressRules::problem('http://unknown.example.invalid:11434'))->toBeNull();
});

it('says what is wrong with an address', function () {
    expect(AddressRules::problem('ftp://10.0.0.12/'))->toBe('Use an address that starts with http:// or https://.')
        ->and(AddressRules::problem('http://user:pass@10.0.0.12/'))->toBe('Leave the user name and password out of the address. If the server needs a key, put it in API key.');
});

it('refuses numeric forms of an address even when nothing resolves them', function (string $url) {
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return [];
        }
    });

    expect(AddressRules::problem($url))->not->toBeNull();
})->with(['http://2852039166/', 'http://0xa9fea9fe/', 'http://0251.0376.0251.0376/', 'http://169.254.43518/', 'http://[::ffff:a9fe:a9fe]/', 'http://metadata.google.internal./']);

it('refuses to pin a name it cannot resolve, so the request never resolves it later', function () {
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return [];
        }
    });

    expect(fn() => AddressRules::pin('http://models.example.invalid:8000/v1'))
        ->toThrow(AiProviderRefused::class, "Coresmith couldn't find models.example.invalid. Check the address.");
});

it('refuses an address that ends in a dot', function () {
    expect(AddressRules::problem('http://models.example.test.:8000/v1'))->toBe('Remove the dot at the end of the address.');
});

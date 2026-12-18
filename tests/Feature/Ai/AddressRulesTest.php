<?php

declare(strict_types=1);

use App\Exceptions\AiProviderRefused;
use App\Services\Ai\AddressPolicy;
use App\Services\Ai\AddressRules;
use App\Services\Ai\E2eAddressPolicy;
use App\Services\Ai\EditionAddressPolicy;
use App\Services\Network\AddressResolver;
use App\Services\Network\LocalAddresses;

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

function addressRulesResolving(array $answers): void
{
    app()->instance(AddressResolver::class, new class($answers) implements AddressResolver
    {
        private int $calls = 0;

        public function __construct(private readonly array $answers) {}

        public function addresses(string $host): array
        {
            $answer = $this->answers[min($this->calls, count($this->answers) - 1)];
            $this->calls++;

            return $answer;
        }
    });
}

it('asks for https on Coresmith Cloud', function () {
    config(['coresmith.edition' => 'cloud']);
    addressRulesResolving([['93.184.216.34']]);

    expect(AddressRules::problem('http://models.example.invalid/v1'))
        ->toBe('Coresmith Cloud only connects to model servers over https. Use an address that starts with https://.');
});

it('refuses private addresses on Coresmith Cloud, however they are written', function (array $resolved, string $url) {
    config(['coresmith.edition' => 'cloud']);
    addressRulesResolving([$resolved]);

    expect(AddressRules::problem($url))
        ->toBe("That address is on a private network, which Coresmith Cloud can't reach. Use your model server's public address.");
})->with([
    'a private name' => [['10.0.0.5'], 'https://models.example.invalid/v1'],
    'one public and one private' => [['93.184.216.34', '10.0.0.5'], 'https://models.example.invalid/v1'],
    'unique local IPv6' => [['fd00::1'], 'https://models.example.invalid/v1'],
    'a mapped private IPv4' => [['::ffff:10.0.0.1'], 'https://models.example.invalid/v1'],
    'shared address space' => [['100.64.0.1'], 'https://models.example.invalid/v1'],
    'loopback' => [[], 'https://127.0.0.1:11434'],
    'nothing' => [[], 'https://0.0.0.0/'],
    'documentation IPv6' => [[], 'https://[2001:db8::1]/'],
    'NAT64' => [['64:ff9b::a00:1'], 'https://models.example.invalid/v1'],
    'IPv4-compatible IPv6' => [['::a00:1'], 'https://models.example.invalid/v1'],
    'site-local IPv6' => [['fec0::1'], 'https://models.example.invalid/v1'],
    'IPv6 multicast' => [['ff02::1'], 'https://models.example.invalid/v1'],
    'IPv4 multicast' => [['224.0.0.1'], 'https://models.example.invalid/v1'],
]);

it('lets Coresmith Cloud reach a model server on the internet', function () {
    config(['coresmith.edition' => 'cloud']);
    addressRulesResolving([['93.184.216.34', '2606:2800:220:1::1']]);

    expect(AddressRules::problem('https://models.example.invalid/v1'))->toBeNull()
        ->and(AddressRules::pin('https://models.example.invalid/v1'))
        ->toBe(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ['models.example.invalid:443:93.184.216.34,[2606:2800:220:1::1]']]]);
});

it('keeps the metadata message on Coresmith Cloud', function () {
    config(['coresmith.edition' => 'cloud']);

    expect(AddressRules::problem('https://169.254.169.254/latest'))
        ->toBe("That address belongs to your cloud provider's internal services. Use your model server's address.");
});

it('refuses to pin a name that turned private after it was checked on Coresmith Cloud', function () {
    config(['coresmith.edition' => 'cloud']);
    addressRulesResolving([['93.184.216.34'], ['10.0.0.5']]);

    expect(fn() => AddressRules::pin('https://models.example.invalid/v1'))
        ->toThrow(AiProviderRefused::class, "That address is on a private network, which Coresmith Cloud can't reach. Use your model server's public address.");
});

it('reaches only public addresses on Cloud and any address on self-hosted or in the Cloud browser tests', function () {
    expect(app(EditionAddressPolicy::class)->publicOnly())->toBeFalse()
        ->and((new E2eAddressPolicy)->publicOnly())->toBeFalse();

    config(['coresmith.edition' => 'cloud']);

    expect(app(EditionAddressPolicy::class)->publicOnly())->toBeTrue()
        ->and(app(AddressPolicy::class)->publicOnly())->toBeTrue();
});

it('refuses Coresmith Cloud\'s own addresses', function () {
    config(['coresmith.edition' => 'cloud']);
    addressRulesResolving([['93.184.216.34']]);
    app()->instance(LocalAddresses::class, new class implements LocalAddresses
    {
        public function all(): array
        {
            return ['93.184.216.34', '10.0.0.2'];
        }
    });

    expect(AddressRules::problem('https://models.example.invalid/v1'))
        ->toBe("That address belongs to Coresmith Cloud. Use your model server's address.");
});

it('asks Cloud owners for an https address and a name, not a private one', function () {
    config(['coresmith.edition' => 'cloud']);

    expect(AddressRules::problem('ftp://models.example.com/'))->toBe('Use an address that starts with https://.')
        ->and(AddressRules::problem('https://2852039166/'))->toBe('Write the address as a name, such as models.example.com.');
});

it('refuses to pin a name that turned into a metadata address after it was checked', function () {
    addressRulesResolving([['93.184.216.34'], ['169.254.169.254']]);

    expect(fn() => AddressRules::pin('http://models.example.invalid:11434'))
        ->toThrow(AiProviderRefused::class, "That address belongs to your cloud provider's internal services. Use your model server's address.");
});

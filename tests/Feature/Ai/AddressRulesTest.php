<?php

declare(strict_types=1);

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
]);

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
        ->and(AddressRules::problem('http://user:pass@10.0.0.12/'))->toBe('Leave the user name and password out of the address. Put a key in API key instead.');
});

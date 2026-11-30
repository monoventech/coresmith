<?php

declare(strict_types=1);

use App\Services\Address\CloudflareDns;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const CLOUDFLARE_DNS_API = 'https://api.cloudflare.test/client/v4';

beforeEach(fn() => config(['coresmith.address.cloudflare_api' => CLOUDFLARE_DNS_API]));

function cloudflareDnsAnswer(array $result): array
{
    return ['success' => true, 'errors' => [], 'result' => $result];
}

function cloudflareDnsRefusal(string $message, int $code = 9109): array
{
    return ['success' => false, 'errors' => [['code' => $code, 'message' => $message]], 'result' => null];
}

test('a token that is active and sees a zone is accepted', function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/user/tokens/verify' => Http::response(cloudflareDnsAnswer(['status' => 'active'])),
        CLOUDFLARE_DNS_API . '/zones?per_page=1' => Http::response(cloudflareDnsAnswer([['id' => 'z1', 'name' => 'coresmith.io']])),
    ]);

    expect(app(CloudflareDns::class)->refusal('good-token'))->toBeNull();

    Http::assertSent(fn(Request $request): bool => $request->hasHeader('Authorization', 'Bearer good-token'));
});

test('a token Cloudflare turns down, or one that sees no zone, is refused with what to do', function (array $verify, array $zones, string $refusal) {
    Http::fake([
        CLOUDFLARE_DNS_API . '/user/tokens/verify' => Http::response(...$verify),
        CLOUDFLARE_DNS_API . '/zones?per_page=1' => Http::response(cloudflareDnsAnswer($zones)),
        CLOUDFLARE_DNS_API . '/accounts*' => Http::response(cloudflareDnsRefusal('Authentication error', 10000), 403),
    ]);

    expect(app(CloudflareDns::class)->refusal('a-token'))->toBe($refusal);
})->with([
    'not a token' => [[cloudflareDnsRefusal('Invalid API Token', 1000), 401], [], "Cloudflare doesn't accept that token. Paste the whole token Cloudflare showed you, or create a new one."],
    'a revoked token' => [[cloudflareDnsAnswer(['status' => 'disabled'])], [], "Cloudflare doesn't accept that token. Paste the whole token Cloudflare showed you, or create a new one."],
    'no zone in sight' => [[cloudflareDnsAnswer(['status' => 'active'])], [], "That token can't see any of your zones. In Cloudflare, add your domain's zone under the token's Zone Resources, then try again."],
]);

test('an account-owned token is checked against the account it belongs to, found from the zones it sees', function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/user/tokens/verify' => Http::response(cloudflareDnsRefusal('Invalid API Token', 1000), 401),
        CLOUDFLARE_DNS_API . '/zones?per_page=1' => Http::response(cloudflareDnsAnswer([['id' => 'z1', 'name' => 'coresmith.io', 'account' => ['id' => 'acc1']]])),
        CLOUDFLARE_DNS_API . '/accounts/acc1/tokens/verify' => Http::response(cloudflareDnsAnswer(['id' => 't1', 'status' => 'active'])),
    ]);

    expect(app(CloudflareDns::class)->refusal('account-token'))->toBeNull();

    Http::assertSent(fn(Request $request): bool => str_ends_with($request->url(), '/accounts/acc1/tokens/verify') && $request->hasHeader('Authorization', 'Bearer account-token'));
    Http::assertNotSent(fn(Request $request): bool => str_contains($request->url(), '/accounts?'));
});

test('an account-owned token that sees no zone finds its account from the accounts it sees, and is told about zones or refused', function (string $status, string $refusal) {
    Http::fake([
        CLOUDFLARE_DNS_API . '/user/tokens/verify' => Http::response(cloudflareDnsRefusal('Invalid API Token', 1000), 401),
        CLOUDFLARE_DNS_API . '/zones?per_page=1' => Http::response(cloudflareDnsAnswer([])),
        CLOUDFLARE_DNS_API . '/accounts?per_page=1' => Http::response(cloudflareDnsAnswer([['id' => 'acc1', 'name' => 'Monoven']])),
        CLOUDFLARE_DNS_API . '/accounts/acc1/tokens/verify' => Http::response(cloudflareDnsAnswer(['id' => 't1', 'status' => $status])),
    ]);

    expect(app(CloudflareDns::class)->refusal('account-token'))->toBe($refusal);
})->with([
    'active' => ['active', "That token can't see any of your zones. In Cloudflare, add your domain's zone under the token's Zone Resources, then try again."],
    'disabled' => ['disabled', "Cloudflare doesn't accept that token. Paste the whole token Cloudflare showed you, or create a new one."],
]);

test("a host's zone is found by walking up its labels", function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones?name=beelink.home.coresmith.io' => Http::response(cloudflareDnsAnswer([])),
        CLOUDFLARE_DNS_API . '/zones?name=home.coresmith.io' => Http::response(cloudflareDnsAnswer([])),
        CLOUDFLARE_DNS_API . '/zones?name=coresmith.io' => Http::response(cloudflareDnsAnswer([['id' => 'z1', 'name' => 'coresmith.io']])),
    ]);

    expect(app(CloudflareDns::class)->zone('a-token', 'beelink.home.coresmith.io'))->toBe(['id' => 'z1', 'name' => 'coresmith.io', 'account' => '']);
});

test('a host in none of the zones the token sees has no zone', function () {
    Http::fake([CLOUDFLARE_DNS_API . '/zones*' => Http::response(cloudflareDnsAnswer([]))]);

    expect(app(CloudflareDns::class)->zone('a-token', 'beelink.example.com'))->toBeNull();
});

test('pointing creates the record when there is none, unproxied and marked as this Coresmith\'s', function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?type=AAAA&name=beelink.coresmith.io' => Http::response(cloudflareDnsAnswer([])),
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records' => Http::response(cloudflareDnsAnswer(['id' => 'r1'])),
    ]);

    app(CloudflareDns::class)->point('a-token', 'z1', 'beelink.coresmith.io', 'AAAA', '2a02:c7c:c0e:b500::248');

    Http::assertSent(fn(Request $request): bool => $request->method() === 'POST'
        && $request->data() === ['type' => 'AAAA', 'name' => 'beelink.coresmith.io', 'content' => '2a02:c7c:c0e:b500::248', 'ttl' => 1, 'proxied' => false, 'comment' => app(CloudflareDns::class)->comment()]);
});

test('pointing updates the first record that differs and deletes any further ones of the same type', function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?type=A&name=beelink.coresmith.io' => Http::response(cloudflareDnsAnswer([
            ['id' => 'r1', 'type' => 'A', 'content' => '151.226.169.196', 'proxied' => false],
            ['id' => 'r2', 'type' => 'A', 'content' => '198.51.100.9', 'proxied' => false],
        ])),
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records/*' => Http::response(cloudflareDnsAnswer(['id' => 'r1'])),
    ]);

    app(CloudflareDns::class)->point('a-token', 'z1', 'beelink.coresmith.io', 'A', '203.0.113.5');

    Http::assertSent(fn(Request $request): bool => $request->method() === 'PATCH' && str_ends_with($request->url(), '/dns_records/r1') && $request->data()['content'] === '203.0.113.5');
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/dns_records/r2'));
});

test('a record that already says this server, written another way, is left alone', function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?type=AAAA&name=beelink.coresmith.io' => Http::response(cloudflareDnsAnswer([
            ['id' => 'r1', 'type' => 'AAAA', 'content' => '2a02:c7c:c0e:b500:0:0:0:248', 'proxied' => false],
        ])),
    ]);

    app(CloudflareDns::class)->point('a-token', 'z1', 'beelink.coresmith.io', 'AAAA', '2a02:c7c:c0e:b500::248');

    Http::assertSentCount(1);
});

test("a record someone put behind Cloudflare's proxy keeps it while it already says this server", function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?type=AAAA&name=beelink.coresmith.io' => Http::response(cloudflareDnsAnswer([
            ['id' => 'r1', 'type' => 'AAAA', 'content' => '2a02:c7c:c0e:b500::248', 'proxied' => true],
        ])),
    ]);

    app(CloudflareDns::class)->point('a-token', 'z1', 'beelink.coresmith.io', 'AAAA', '2a02:c7c:c0e:b500::248');

    Http::assertSentCount(1);
});

test("a proxied record that points elsewhere moves to this server and stays behind Cloudflare's proxy", function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?type=AAAA&name=beelink.coresmith.io' => Http::response(cloudflareDnsAnswer([
            ['id' => 'r1', 'type' => 'AAAA', 'content' => '2a02:c7c:c0e:b500::99', 'proxied' => true],
        ])),
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records/*' => Http::response(cloudflareDnsAnswer(['id' => 'r1'])),
    ]);

    app(CloudflareDns::class)->point('a-token', 'z1', 'beelink.coresmith.io', 'AAAA', '2a02:c7c:c0e:b500::248');

    Http::assertSent(fn(Request $request): bool => $request->method() === 'PATCH'
        && $request->data()['content'] === '2a02:c7c:c0e:b500::248'
        && $request->data()['proxied'] === true);
});

test("Cloudflare's refusal reaches whoever asked, in its own words", function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?type=A&name=beelink.coresmith.io' => Http::response(cloudflareDnsAnswer([])),
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records' => Http::response(cloudflareDnsRefusal('Authentication error', 10000), 403),
    ]);

    expect(fn() => app(CloudflareDns::class)->point('a-token', 'z1', 'beelink.coresmith.io', 'A', '203.0.113.5'))
        ->toThrow(RuntimeException::class, 'Cloudflare refused the change: Authentication error.');
});

const CLOUDFLARE_DNS_OTHER_CORESMITH = 'Managed by Coresmith at dev.coresmith.test (0123456789ab)';

test("records carry this Coresmith's address and a mark made from its key, so two Coresmiths sharing a zone tell their records apart", function () {
    config(['app.url' => 'https://app.coresmith.test']);
    $mark = app(CloudflareDns::class)->owner();

    expect(app(CloudflareDns::class)->comment())->toBe("Managed by Coresmith at app.coresmith.test ({$mark})")
        ->and($mark)->toMatch('/^[0-9a-f]{12}$/');

    config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);

    expect(app(CloudflareDns::class)->owner())->not->toBe($mark);
});

test("an address too long for Cloudflare's comment leaves only the mark", function () {
    config(['app.url' => 'https://' . str_repeat('a', 60) . '.example.test']);
    $dns = app(CloudflareDns::class);

    expect($dns->comment())->toBe("Managed by Coresmith ({$dns->owner()})");
});

test("a record is this Coresmith's by its mark, and an older Coresmith record only on a name it holds or when it points at the team's servers", function (array $record, ?array $own, bool $ours) {
    config(['app.url' => 'https://app.coresmith.test']);
    $dns = app(CloudflareDns::class);
    $comment = str_replace('{mark}', $dns->owner(), (string) ($record['comment'] ?? ''));

    expect($dns->ours([...$record, 'comment' => $comment === '' ? null : $comment], $own))->toBe($ours);
})->with([
    'marked by this Coresmith' => [['content' => '198.51.100.1', 'comment' => 'Managed by Coresmith at app.coresmith.test ({mark})'], [], true],
    'marked by this Coresmith before its address changed' => [['content' => '198.51.100.1', 'comment' => 'Managed by Coresmith at old.coresmith.test ({mark})'], [], true],
    'marked by another Coresmith' => [['content' => '198.51.100.1', 'comment' => CLOUDFLARE_DNS_OTHER_CORESMITH], null, false],
    'made by hand' => [['content' => '198.51.100.1', 'comment' => null], null, false],
    'made by hand with a note' => [['content' => '198.51.100.1', 'comment' => 'Managed by Coresmithy ({mark})'], null, false],
    'older, on a name this Coresmith holds' => [['content' => '198.51.100.1', 'comment' => 'Managed by Coresmith'], null, true],
    "older, pointing at the team's server" => [['content' => '203.0.113.7', 'comment' => 'Managed by Coresmith'], ['203.0.113.7'], true],
    "older, pointing at the team's tunnel" => [['content' => 'F00D.cfargotunnel.com.', 'comment' => 'Managed by Coresmith'], ['f00d.cfargotunnel.com'], true],
    'older, pointing somewhere else' => [['content' => '192.0.2.50', 'comment' => 'Managed by Coresmith'], ['203.0.113.7'], false],
]);

test('claiming a name changes nothing while an address record there belongs to another Coresmith or to someone else', function (array $record) {
    Http::fake([CLOUDFLARE_DNS_API . '/zones/z1/dns_records?*' => Http::response(cloudflareDnsAnswer([['id' => 'r1', 'name' => 'shop.coresmith.app', ...$record]]))]);

    expect(app(CloudflareDns::class)->claim('a-token', 'z1', 'shop.coresmith.app', 'A', '203.0.113.5'))->toBeFalse();

    Http::assertSentCount(1);
})->with([
    'another Coresmith' => [['type' => 'A', 'content' => '198.51.100.9', 'comment' => CLOUDFLARE_DNS_OTHER_CORESMITH]],
    'an alias someone added' => [['type' => 'CNAME', 'content' => 'shops.example.net', 'comment' => null]],
]);

test("a record that doesn't hold an address, like a site check's TXT, sits beside the address without blocking it", function () {
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?*' => Http::response(cloudflareDnsAnswer([['id' => 'r1', 'type' => 'TXT', 'name' => 'shop.coresmith.app', 'content' => 'google-site-verification=abc', 'comment' => null]])),
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records' => Http::response(cloudflareDnsAnswer(['id' => 'r2'])),
    ]);
    $dns = app(CloudflareDns::class);

    expect($dns->elsewhere('a-token', 'z1', 'shop.coresmith.app', []))->toBeFalse()
        ->and($dns->claim('a-token', 'z1', 'shop.coresmith.app', 'A', '203.0.113.5'))->toBeTrue();

    Http::assertSent(fn(Request $request): bool => $request->method() === 'POST' && $request->data()['type'] === 'A');
    Http::assertNotSent(fn(Request $request): bool => $request->method() === 'DELETE');
});

test("claiming a name gives an older Coresmith record this Coresmith's mark, even when it already points here", function () {
    config(['app.url' => 'https://app.coresmith.test']);
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?*' => Http::response(cloudflareDnsAnswer([['id' => 'r1', 'type' => 'A', 'name' => 'shop.coresmith.app', 'content' => '203.0.113.5', 'proxied' => false, 'comment' => 'Managed by Coresmith']])),
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records/r1' => Http::response(cloudflareDnsAnswer(['id' => 'r1'])),
    ]);
    $dns = app(CloudflareDns::class);

    expect($dns->claim('a-token', 'z1', 'shop.coresmith.app', 'A', '203.0.113.5'))->toBeTrue();

    Http::assertSent(fn(Request $request): bool => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/dns_records/r1')
        && $request->data() === ['type' => 'A', 'name' => 'shop.coresmith.app', 'content' => '203.0.113.5', 'ttl' => 1, 'proxied' => false, 'comment' => $dns->comment()]);
});

test('a record this Coresmith already wrote, saying the same thing, is left as it is', function () {
    config(['app.url' => 'https://app.coresmith.test']);
    $dns = app(CloudflareDns::class);
    Http::fake([CLOUDFLARE_DNS_API . '/zones/z1/dns_records?*' => Http::response(cloudflareDnsAnswer([['id' => 'r1', 'type' => 'AAAA', 'name' => 'shop.coresmith.app', 'content' => '2001:db8:0:0::5', 'proxied' => false, 'comment' => $dns->comment()]]))]);

    expect($dns->claim('a-token', 'z1', 'shop.coresmith.app', 'AAAA', '2001:db8::5'))->toBeTrue();

    Http::assertSentCount(1);
});

test("letting a name go removes this Coresmith's records and older Coresmith ones, never another Coresmith's or a hand-made one", function () {
    config(['app.url' => 'https://app.coresmith.test']);
    $dns = app(CloudflareDns::class);
    Http::fake([
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records?*' => Http::response(cloudflareDnsAnswer([
            ['id' => 'mine', 'type' => 'A', 'content' => '203.0.113.5', 'comment' => $dns->comment()],
            ['id' => 'older', 'type' => 'AAAA', 'content' => '2001:db8::5', 'comment' => 'Managed by Coresmith'],
            ['id' => 'other', 'type' => 'A', 'content' => '198.51.100.9', 'comment' => CLOUDFLARE_DNS_OTHER_CORESMITH],
            ['id' => 'hand', 'type' => 'A', 'content' => '192.0.2.50', 'comment' => null],
        ])),
        CLOUDFLARE_DNS_API . '/zones/z1/dns_records/*' => Http::response(cloudflareDnsAnswer(['id' => 'gone'])),
    ]);

    $dns->forget('a-token', 'z1', 'shop.coresmith.app');

    expect(Http::recorded(fn(Request $request): bool => $request->method() === 'DELETE')->map(fn(array $pair): string => basename($pair[0]->url()))->values()->all())->toBe(['mine', 'older']);
});

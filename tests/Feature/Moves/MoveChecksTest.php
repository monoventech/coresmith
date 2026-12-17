<?php

declare(strict_types=1);

use App\Services\Moves\MoveChecks;
use App\Services\Network\LocalAddresses;
use Tests\Support\CloudBilling;
use Tests\Support\MovePayloads;

/**
 * @return array<string, mixed>
 */
function moveChecksPayload(): array
{
    return MovePayloads::selfHosted();
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function moveChecksWith(string $list, array $changes): array
{
    $payload = moveChecksPayload();
    $payload[$list][0] = [...$payload[$list][0], ...$changes];

    return $payload;
}

beforeEach(function () {
    app()->instance(LocalAddresses::class, new class implements LocalAddresses
    {
        public function all(): array
        {
            return ['127.0.0.1', '::1', '203.0.113.10'];
        }
    });
});

test('a well-formed move file has no problems on either edition', function () {
    expect(app(MoveChecks::class)->problems(moveChecksPayload()))->toBe([]);

    CloudBilling::enable();

    expect(app(MoveChecks::class)->problems(moveChecksPayload()))->toBe([]);
});

test('Coresmith Cloud refuses a server it could only reach inside its own network', function (string $address) {
    CloudBilling::enable();

    expect(app(MoveChecks::class)->problems(moveChecksWith('servers', ['ip_address' => $address])))
        ->toBe(["web-01 is at {$address}, which Coresmith Cloud can't reach. Give it a public address before you move the team."]);
})->with(['a private network' => '10.0.0.5', 'loopback' => '127.0.0.1', 'Tailscale and carrier NAT' => '100.100.100.100', "Coresmith Cloud's own machine" => '203.0.113.10']);

test('a self-hosted Coresmith takes a server on a private network', function () {
    expect(app(MoveChecks::class)->problems(moveChecksWith('servers', ['ip_address' => '10.0.0.5'])))->toBe([]);
});

test('a server whose connection details are broken is refused', function (array $changes) {
    CloudBilling::enable();

    expect(app(MoveChecks::class)->problems(moveChecksWith('servers', $changes)))
        ->toBe(["web-01's connection details in the file aren't valid. Download the move file again."]);
})->with([
    'port 0' => [['ssh_port' => 0]],
    'port 70000' => [['ssh_port' => 70000]],
    'a user with a space' => [['ssh_user' => 'ro ot']],
    'a fingerprint that is not SHA256' => [['host_key_fingerprint' => 'MD5:xx']],
    'a private key that does not parse' => [['ssh_private_key' => 'not a key']],
    'an address that is not one' => [['ip_address' => 'web-01.example.com']],
    'a runtime user Coresmith does not use' => [['meta' => ['cpu_cores' => 2, 'runtime_user' => 'root']]],
]);

test('the machine Coresmith ran on moves with the runtime user its apps already use', function () {
    $payload = moveChecksWith('servers', ['meta' => ['cpu_cores' => 2, 'runtime_user' => 'coresmith-runtime']]);

    expect(app(MoveChecks::class)->problems($payload))->toBe([]);

    CloudBilling::enable();

    expect(app(MoveChecks::class)->problems($payload))->toBe([]);
});

test('an app whose settings are broken is refused', function (array $changes) {
    CloudBilling::enable();

    expect(app(MoveChecks::class)->problems(moveChecksWith('applications', $changes)))
        ->toBe(["storefront's settings in the file aren't valid. Download the move file again."]);
})->with([
    'a slug that climbs out' => [['slug' => '../x']],
    'a system user with a command in it' => [['system_user' => 'root;rm']],
    'a domain that is not one' => [['domain' => 'not a domain']],
    'a server the file does not have' => [['server' => 's9']],
    'a type Coresmith does not know' => [['type' => 'cobol']],
]);

test('a database whose settings are broken is refused', function () {
    CloudBilling::enable();

    expect(app(MoveChecks::class)->problems(moveChecksWith('databases', ['name' => 'drop table;'])))
        ->toBe(["The drop table; database's settings in the file aren't valid. Download the move file again."]);
});

test("a server's database engines have to make sense", function (mixed $engines, bool $fine) {
    expect(app(MoveChecks::class)->problems(moveChecksWith('servers', ['engines' => $engines])) === [])->toBe($fine);
})->with([
    'an older file without them' => [null, true],
    'PostgreSQL and MySQL' => [[['type' => 'postgresql', 'memory_mb' => 2048, 'max_connections' => 200, 'version' => '18.1', 'upgrade' => ['state' => 'done', 'from' => 17, 'to' => 18, 'kept' => 17, 'kept_until' => '2026-12-24T10:00:00+00:00']], ['type' => 'mysql', 'memory_mb' => null, 'version' => '8.0.46']], true],
    'the same one twice' => [[['type' => 'postgresql'], ['type' => 'postgresql']], false],
    'one Coresmith does not run' => [[['type' => 'oracle']], false],
    'an old version that is no number' => [[['type' => 'postgresql', 'upgrade' => ['state' => 'done', 'kept' => '17; reboot']]], false],
    'a version that is more than one' => [[['type' => 'postgresql', 'version' => "18.1\nreboot"]], false],
    'an upgrade that is still running' => [[['type' => 'postgresql', 'upgrade' => ['state' => 'running', 'kept' => 17]]], false],
    'an upgrade without a state' => [[['type' => 'postgresql', 'upgrade' => ['kept' => 17]]], false],
    'a date that is none' => [[['type' => 'postgresql', 'upgrade' => ['state' => 'done', 'kept_until' => 'soon enough']]], false],
]);

test('connection pooling has to make sense', function (?array $pool, bool $fine) {
    expect(app(MoveChecks::class)->problems(moveChecksWith('databases', ['pool' => $pool])) === [])->toBe($fine);
})->with([
    'none' => [null, true],
    'on' => [['mode' => 'session', 'size' => 20, 'state' => 'on', 'switched_at' => '2026-12-16T10:00:00Z'], true],
    'an unknown way to pool' => [['mode' => 'statement', 'size' => 20, 'state' => 'on', 'switched_at' => null], false],
    'no size' => [['mode' => 'session', 'state' => 'on', 'switched_at' => null], false],
    'half set up' => [['mode' => 'session', 'size' => 20, 'state' => 'starting', 'switched_at' => null], false],
]);

test("a database's saved queries have to fit", function (array $queries, bool $fine) {
    CloudBilling::enable();

    expect(app(MoveChecks::class)->problems(moveChecksWith('databases', ['queries' => $queries])) === [])->toBe($fine);
})->with([
    'none' => [[], true],
    'one' => [[['name' => 'Orders', 'sql' => 'SELECT 1']], true],
    'two with one name' => [[['name' => 'Orders', 'sql' => 'SELECT 1'], ['name' => 'orders', 'sql' => 'SELECT 2']], false],
    'one without SQL' => [[['name' => 'Orders']], false],
    'a list for a name' => [[['name' => [], 'sql' => 'SELECT 1'], ['name' => 'Orders', 'sql' => 'SELECT 2']], false],
    'too many' => [array_map(fn(int $n): array => ['name' => "Query {$n}", 'sql' => 'SELECT 1'], range(1, 51)), false],
]);

test("a database's other users have to be ones Coresmith could have made", function (array $users, bool $fine) {
    CloudBilling::enable();

    expect(app(MoveChecks::class)->problems(moveChecksWith('databases', ['users' => $users])) === [])->toBe($fine);
})->with([
    'none' => [[], true],
    'a reader' => [[['name' => 'analytics', 'access' => 'read', 'password' => 'secret']], true],
    'a name with a quote in it' => [[['name' => 'a"; DROP ROLE x', 'access' => 'read', 'password' => 'secret']], false],
    'an access Coresmith does not know' => [[['name' => 'analytics', 'access' => 'superuser', 'password' => 'secret']], false],
    'no password' => [[['name' => 'analytics', 'access' => 'read']], false],
]);

test("Coresmith Cloud checks the team's S3 settings like its own form", function () {
    CloudBilling::enable();
    $payload = moveChecksPayload();
    $payload['backup_destination']['endpoint'] = 'http://bucket.example.com';

    expect(app(MoveChecks::class)->problems($payload))
        ->toBe(["The team's S3 backup settings in the file aren't valid. Use an https:// address, like https://s3.eu-central-1.amazonaws.com."]);
});

test('Coresmith Cloud invites at most 50 teammates from one move', function () {
    CloudBilling::enable();
    $payload = moveChecksPayload();
    $payload['members'] = array_map(fn(int $n): array => ['email' => "mate{$n}@acme.test", 'role' => 'member'], range(1, 51));

    expect(app(MoveChecks::class)->problems($payload))
        ->toBe(['This team has more than 50 teammates to invite. Move it with fewer, then invite the rest here.']);
});

test('a self-hosted Coresmith takes a team with more than 50 teammates', function () {
    $payload = moveChecksPayload();
    $payload['members'] = array_map(fn(int $n): array => ['email' => "mate{$n}@acme.test", 'role' => 'member'], range(1, 51));

    expect(app(MoveChecks::class)->problems($payload))->toBe([]);
});

test('records the importer skips because a newer Coresmith made them are not judged', function () {
    CloudBilling::enable();
    $payload = moveChecksPayload();
    $payload['package_credentials'][] = ['project' => null, 'source' => 'cargo', 'target' => 'crates.acme.test', 'scope' => null, 'username' => null, 'secret' => 'not judged'];
    $payload['source_providers'][] = ['ref' => 'fj', 'type' => 'forgejo', 'name' => 'Forgejo', 'custom_host' => 'not a host'];

    expect(app(MoveChecks::class)->problems($payload))->toBe([]);
});

test('only the first ten problems are listed', function () {
    CloudBilling::enable();
    $payload = moveChecksPayload();
    $payload['servers'] = array_map(fn(int $n): array => [...$payload['servers'][0], 'ref' => "s{$n}", 'name' => "web-{$n}", 'ip_address' => "10.0.0.{$n}"], range(1, 12));

    expect(app(MoveChecks::class)->problems($payload))->toHaveCount(10);
});

test('a replica in the file names two of its servers and a password Coresmith could have made', function (array $changes, bool $fine) {
    $payload = moveChecksPayload();
    $payload['servers'][] = [...$payload['servers'][0], 'ref' => 'other', 'name' => 'db-02', 'ip_address' => '203.0.113.44'];
    $payload['replicas'] = [['server' => $payload['servers'][0]['ref'], 'replica_server' => 'other', 'type' => 'postgresql', 'state' => 'following', 'password' => 'ReplicaPasswordThatMoves1', 'major' => 18, 'bytes' => 1024, 'copied_at' => null, 'switched_at' => null, ...$changes]];

    expect(in_array("A replica's settings in the file aren't valid. Download the move file again.", app(MoveChecks::class)->problems($payload), true))->toBe(!$fine);
})->with([
    'as Coresmith writes it' => [[], true],
    'of MariaDB 11.8' => [['type' => 'mysql', 'major' => 1108], true],
    'of something that has no replicas' => [['type' => 'redis'], false],
    'a server that is not in the file' => [['replica_server' => 'nobody'], false],
    'a password that breaks out of its quotes' => [['password' => "x'; DROP ROLE postgres; --aaaaaaaa"], false],
    'one that is still copying' => [['state' => 'copying'], false],
]);

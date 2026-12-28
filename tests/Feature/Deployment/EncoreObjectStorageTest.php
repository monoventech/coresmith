<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\RefreshEncoreConfig;
use App\Models\Application;
use App\Models\ApplicationBucket;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Detection\Blocker;
use App\Services\Panel\ActivityFeed;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn() => Queue::fake());

function encoreObjectStorageMember(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function encoreObjectStorageApp(?Team $team = null, array $buckets = ['avatars', 'exports'], array $attributes = []): Application
{
    $team ??= Team::factory()->create();
    $server = Server::factory()->for($team)->create(['name' => 'web-1']);
    $tooling = ['mains' => ['.' => 'users'], 'web' => '.', 'vendored' => false, 'templ' => null, 'listen' => [], 'flag' => null, 'grpc' => false, 'goose' => null, 'encore' => ['service' => 'users', 'buckets' => $buckets]];

    return Application::factory()->for($team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'users', 'name' => 'users', 'current_release' => '20261228-080000', 'env_variables' => null, 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

function encoreObjectStorageFacts(string $body): RepositoryFacts
{
    $content = "package main\n\nimport (\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n\t\"sdk.encore.dev/v2/storage/objects\"\n)\n\n{$body}\nfunc main() {\n\tencore.Run(http.NewServeMux())\n}\n";
    $lines = [];

    foreach (explode("\n", $content) as $index => $line) {
        if (preg_match('~' . RepositoryProbe::goPattern($content) . '~', $line) === 1) {
            $lines[] = [$index + 1, trim($line)];
        }
    }

    return new RepositoryFacts(
        ['go.mod' => "module users\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => '{"name": "users"}'],
        markers: ['go.sum'],
        complete: true,
        goLines: ['main.go' => $lines],
    );
}

function encoreObjectStorageConnect(Application $application, array $attributes = []): ApplicationBucket
{
    return $application->bucket()->create(['endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'shop-files', 'prefix' => null, 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key', 'public_base_url' => null, ...$attributes]);
}

function encoreObjectStorageUrl(Application $application): string
{
    return route('servers.applications.bucket.update', [$application->server, $application]);
}

test("a service's declared buckets are found in its code, and Coresmith lets it use them", function () {
    $facts = encoreObjectStorageFacts("var avatars = objects.NewBucket(\"avatars\", objects.BucketConfig{Versioned: false})\nvar exports = objects.Named(\"exports\")\n");
    $language = ApplicationType::Go->language();

    expect($language->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts)['encore']['buckets'])->toBe(['avatars', 'exports'])
        ->and(array_map(fn(Blocker $blocker): array => $blocker->toArray(), $language->checks(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), 'encore', $facts, 'x86_64')))->toBe([]);
});

test('the config puts each declared bucket in a folder of its own on the connected bucket', function (array $connection, array $buckets) {
    $application = encoreObjectStorageApp();
    encoreObjectStorageConnect($application, $connection);

    expect(app(EncoreInfraConfig::class)->for($application)['object_storage'])->toBe([[
        'type' => 's3',
        'region' => 'eu-central-1',
        ...(array_key_exists('endpoint', $connection) && $connection['endpoint'] === null ? [] : ['endpoint' => 'https://s3.example.com']),
        'access_key_id' => 'AKIAEXAMPLE',
        'secret_access_key' => 'secret/key',
        'buckets' => $buckets,
    ]]);
})->with([
    'a folder' => [['prefix' => 'users'], ['avatars' => ['name' => 'shop-files', 'key_prefix' => 'users/avatars/'], 'exports' => ['name' => 'shop-files', 'key_prefix' => 'users/exports/']]],
    'a prefix' => [['prefix' => 'shop/files'], ['avatars' => ['name' => 'shop-files', 'key_prefix' => 'shop/files/avatars/'], 'exports' => ['name' => 'shop-files', 'key_prefix' => 'shop/files/exports/']]],
    'a public address' => [['prefix' => 'users', 'public_base_url' => 'https://cdn.example.com/'], ['avatars' => ['name' => 'shop-files', 'key_prefix' => 'users/avatars/', 'public_base_url' => 'https://cdn.example.com/users/avatars'], 'exports' => ['name' => 'shop-files', 'key_prefix' => 'users/exports/', 'public_base_url' => 'https://cdn.example.com/users/exports']]],
    'Amazon S3, with no endpoint' => [['prefix' => 'users', 'endpoint' => null], ['avatars' => ['name' => 'shop-files', 'key_prefix' => 'users/avatars/'], 'exports' => ['name' => 'shop-files', 'key_prefix' => 'users/exports/']]],
]);

test('a service with buckets and nothing connected gets no object storage, and its deploy says what to do', function (array $buckets, string $note) {
    $application = encoreObjectStorageApp(buckets: $buckets);
    $facts = encoreObjectStorageFacts(implode('', array_map(fn(string $bucket): string => "var {$bucket} = objects.NewBucket(\"{$bucket}\", objects.BucketConfig{})\n", $buckets)));

    expect(app(EncoreInfraConfig::class)->for($application))->not->toHaveKey('object_storage')
        ->and(ApplicationType::Go->language()->deployNotes($application, $facts))->toContain($note);
})->with([
    'one bucket' => [['avatars'], "encore: the service declares the bucket avatars, and no object storage is connected to the app, so the service can't reach it. Connect a bucket on the app's page, then deploy again."],
    'two buckets' => [['avatars', 'exports'], "encore: the service declares the buckets avatars and exports, and no object storage is connected to the app, so the service can't reach them. Connect a bucket on the app's page, then deploy again."],
]);

test('an owner connects a bucket, its keys go into the vault, and the running service picks it up', function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->put(encoreObjectStorageUrl($application), ['endpoint' => 'https://s3.example.com/', 'region' => 'eu-central-1', 'bucket' => 'shop-files', 'prefix' => '/shop/', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key', 'public_base_url' => ''])
        ->assertRedirect()
        ->assertSessionHas('success', 'Saved. users restarts with the bucket in a few seconds.');

    $bucket = $application->bucket()->firstOrFail();

    expect($bucket->only(['endpoint', 'region', 'bucket', 'prefix', 'access_key_id', 'secret_access_key', 'public_base_url']))->toBe(['endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'shop-files', 'prefix' => 'shop', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key', 'public_base_url' => null])
        ->and(session('_old_input'))->toBeNull()
        ->and(DB::table('application_buckets')->value('secret_access_key'))->not->toContain('secret/key')
        ->and(DB::table('application_buckets')->value('access_key_id'))->not->toContain('AKIAEXAMPLE');

    Queue::assertPushed(RefreshEncoreConfig::class, fn(RefreshEncoreConfig $job): bool => $job->application->is($application));
});

test('changing a bucket keeps its saved keys when they are left blank', function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);
    encoreObjectStorageConnect($application);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->put(encoreObjectStorageUrl($application), ['endpoint' => '', 'region' => 'us-east-1', 'bucket' => 'shop-uploads', 'access_key_id' => '', 'secret_access_key' => ''])
        ->assertSessionHasNoErrors();

    expect($application->bucket()->firstOrFail()->only(['endpoint', 'region', 'bucket', 'access_key_id', 'secret_access_key']))->toBe(['endpoint' => null, 'region' => 'us-east-1', 'bucket' => 'shop-uploads', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key']);
});

test("a bucket's details are checked, saying what to fix", function (array $input, string $field, string $message) {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->put(encoreObjectStorageUrl($application), [...['region' => 'eu-central-1', 'bucket' => 'shop-files', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key'], ...$input])
        ->assertSessionHasErrors([$field => $message]);

    expect($application->bucket()->exists())->toBeFalse();
})->with([
    'an endpoint that is not a web address' => [['endpoint' => 'ftp://files.example.com'], 'endpoint', 'Use an http:// or https:// address, like https://s3.eu-central-1.amazonaws.com.'],
    'a region with capitals' => [['region' => 'Europe'], 'region', "Use the bucket's region, like eu-central-1."],
    'a bucket name with an underscore' => [['bucket' => 'shop_files'], 'bucket', "That isn't a bucket name. Use lowercase letters, digits, dots and hyphens."],
    'a prefix that climbs out' => [['prefix' => 'shop/../other'], 'prefix', "Use letters, digits and ! _ . * ' ( ) / -, and no two dots in a row."],
    'a public address that is not one' => [['public_base_url' => 'cdn'], 'public_base_url', 'Use an https:// address, like https://cdn.example.com.'],
    'no access key' => [['access_key_id' => ''], 'access_key_id', 'Enter the access key ID.'],
]);

test("a member who can't change an app's settings can't connect or disconnect its bucket", function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);
    encoreObjectStorageConnect($application);
    $member = encoreObjectStorageMember($team, TeamRole::Member);

    $this->actingAs($member)->put(encoreObjectStorageUrl($application), ['region' => 'us-east-1', 'bucket' => 'other'])->assertForbidden();
    $this->actingAs($member)->delete(route('servers.applications.bucket.destroy', [$application->server, $application]))->assertForbidden();

    expect($application->bucket()->firstOrFail()->bucket)->toBe('shop-files');
});

test('disconnecting removes the bucket, and the running service restarts without it', function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);
    encoreObjectStorageConnect($application);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->delete(route('servers.applications.bucket.destroy', [$application->server, $application]))
        ->assertSessionHas('success', 'Disconnected. users restarts without the bucket in a few seconds.');

    expect($application->bucket()->exists())->toBeFalse();

    Queue::assertPushed(RefreshEncoreConfig::class);
});

test("the app page shows an Encore service's buckets and its connection, never its keys", function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);
    encoreObjectStorageConnect($application, ['prefix' => 'shop']);

    $response = $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))->get(route('servers.applications.show', [$application->server, $application]));

    $response->assertInertia(fn(Assert $page) => $page
        ->where('application.object_storage.declared', ['avatars', 'exports'])
        ->where('application.object_storage.connected', ['endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'shop-files', 'prefix' => 'shop', 'public_base_url' => null, 'folders' => ['shop/avatars/', 'shop/exports/']])
        ->where('application.object_storage.update_href', encoreObjectStorageUrl($application))
        ->where('application.object_storage.destroy_href', route('servers.applications.bucket.destroy', [$application->server, $application])));

    expect($response->getContent())->not->toContain('secret/key')->not->toContain('AKIAEXAMPLE');
});

test('apps that declare no bucket get no object storage on their page', function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team, []);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn(Assert $page) => $page->where('application.object_storage', null));
});

test("a folder left empty becomes one of the app's own, kept even when the app's name changes", function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);
    $folder = 'users-' . strtolower(substr((string) $application->id, -6));

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->put(encoreObjectStorageUrl($application), ['region' => 'eu-central-1', 'bucket' => 'shop-files', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key'])
        ->assertSessionHasNoErrors();

    $application->forceFill(['slug' => 'users-2'])->save();

    expect($application->bucket()->firstOrFail()->prefix)->toBe($folder)
        ->and(app(EncoreInfraConfig::class)->for($application->fresh())['object_storage'][0]['buckets']['avatars']['key_prefix'])->toBe("{$folder}/avatars/");
});

test('a folder another app of the team already keeps its files in is refused', function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);
    $other = encoreObjectStorageApp($team, attributes: ['slug' => 'billing', 'name' => 'billing']);
    encoreObjectStorageConnect($other, ['prefix' => 'shop']);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->put(encoreObjectStorageUrl($application), ['endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'shop-files', 'prefix' => '/shop/', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key'])
        ->assertSessionHasErrors(['prefix' => 'billing already keeps its files in this folder of shop-files. Choose another folder.']);

    expect($application->bucket()->exists())->toBeFalse();
});

test('a refused form keeps the secret key out of what it sends back', function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->put(encoreObjectStorageUrl($application), ['region' => 'Europe', 'bucket' => 'shop-files', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key'])
        ->assertSessionHasErrors('region');

    expect(session('_old_input'))->toHaveKey('bucket')->not->toHaveKey('secret_access_key');
});

test('the server in the address has to be the one the app runs on', function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);
    $elsewhere = Server::factory()->for($team)->create(['name' => 'web-2']);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->put(route('servers.applications.bucket.update', [$elsewhere, $application]), ['region' => 'eu-central-1', 'bucket' => 'shop-files', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key'])
        ->assertNotFound();
});

test('a save says when the service picks the bucket up', function (array $attributes, array $buckets, bool $refreshed, string $saved, string $disconnected) {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team, $buckets, $attributes);
    $owner = encoreObjectStorageMember($team, TeamRole::Owner);

    $this->actingAs($owner)
        ->put(encoreObjectStorageUrl($application), ['region' => 'eu-central-1', 'bucket' => 'shop-files', 'prefix' => 'shop', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key'])
        ->assertSessionHas('success', $saved);
    $this->actingAs($owner)
        ->delete(route('servers.applications.bucket.destroy', [$application->server, $application]))
        ->assertSessionHas('success', $disconnected);

    $refreshed ? Queue::assertPushed(RefreshEncoreConfig::class, 2) : Queue::assertNotPushed(RefreshEncoreConfig::class);
})->with([
    'before its first deploy' => [['current_release' => null], ['avatars'], false, 'Saved. The first deploy gives users the bucket.', 'Disconnected.'],
    'while it is stopped' => [['power_state' => PowerState::Stopped], ['avatars'], true, 'Saved. users picks up the bucket when it starts again.', "Disconnected. users won't have the bucket when it starts again."],
    'when the service declares no buckets now' => [[], [], false, 'Saved.', 'Disconnected.'],
]);

test('a connected app whose service declares no buckets now still shows its bucket, to disconnect', function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team, []);
    encoreObjectStorageConnect($application, ['prefix' => 'shop']);

    $this->actingAs(encoreObjectStorageMember($team, TeamRole::Owner))
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn(Assert $page) => $page
            ->where('application.object_storage.declared', [])
            ->where('application.object_storage.connected.bucket', 'shop-files')
            ->where('application.object_storage.connected.folders', []));
});

test("the server's activity says when an app keeps its buckets somewhere, and when it stops", function () {
    $team = Team::factory()->create();
    $application = encoreObjectStorageApp($team);
    $owner = encoreObjectStorageMember($team, TeamRole::Owner);

    $this->actingAs($owner)->put(encoreObjectStorageUrl($application), ['region' => 'eu-central-1', 'bucket' => 'shop-files', 'prefix' => 'shop', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'secret/key']);
    $this->actingAs($owner)->delete(route('servers.applications.bucket.destroy', [$application->server, $application]));

    $sentences = collect(app(ActivityFeed::class)->forServer($application->server))->map(fn(array $row): string => implode('', array_column($row['parts'], 'text')));

    expect($sentences->all())->toContain('users keeps its buckets in shop-files')->toContain('users no longer keeps its buckets in shop-files');
});

<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;

function releasesMember(Team $team, TeamRole $role = TeamRole::Member): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function releasesApp(Team $team, array $attributes = []): Application
{
    return Application::factory()->for($team)->for(Server::factory()->for($team)->create(['name' => 'web-1']))->create(array_merge([
        'name' => 'Shop',
        'repository_branch' => 'main',
    ], $attributes));
}

function releasesShipped(Application $application, string $release, int $hoursAgo, array $attributes = []): Deployment
{
    return Deployment::factory()->for($application)->create(array_merge([
        'status' => DeploymentStatus::Succeeded,
        'release' => $release,
        'started_at' => now()->subHours($hoursAgo)->subMinutes(2),
        'finished_at' => now()->subHours($hoursAgo),
    ], $attributes));
}

function releasesUrl(Application $application, array $query = []): string
{
    return route('servers.applications.releases.index', [$application->server, $application, ...$query]);
}

function releasesRollback(Application $application, string $description, int $minutesAgo, string $to = '20260912090000'): void
{
    $activity = activity()->performedOn($application)->withProperties(['from' => '20260913120000', 'to' => $to])->log($description);
    $activity->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
}

function releasesWentLive(Application $application, string $release, int $minutesAgo): Deployment
{
    return Deployment::factory()->for($application)->create([
        'status' => DeploymentStatus::Failed,
        'release' => $release,
        'started_at' => now()->subMinutes($minutesAgo + 2),
        'finished_at' => now()->subMinutes($minutesAgo),
        'log' => "[13:00:01] swap: current → releases/{$release}\n[13:00:05] deploy failed after the symlink swap. releases/{$release} is live, check its processes.",
    ]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-13 14:05:09'));
});

function releasesRow(Application $application, ?Deployment $live = null, array $query = [], bool $rolledBack = false): array
{
    return [
        'id' => $application->id,
        'name' => $application->name,
        'server' => 'web-1',
        'tags' => $application->tags,
        'href' => releasesUrl($application, $query),
        'release' => $application->current_release === null ? null : 'releases/' . Formats::release($application->current_release),
        'tag' => $live?->tag,
        'commit' => $live?->commit_hash === null ? null : substr($live->commit_hash, 0, 7),
        'subject' => Formats::subject($live?->commit_message),
        'rolled_back' => $rolledBack,
        'when' => Formats::when($live?->finished_at),
        'full' => Formats::absolute($live?->finished_at),
    ];
}

test('the releases link lists every app the person can see, grouped by project, each with its live release', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->for($team)->create(['name' => 'Storefront']);
    $other = Project::factory()->for($team)->create(['name' => 'Analytics']);
    $shop = releasesApp($team, ['name' => 'shop', 'project_id' => $project->id, 'tags' => ['production'], 'current_release' => '20260913120000']);
    $preview = releasesApp($team, ['name' => 'shop-preview', 'project_id' => $project->id, 'tags' => ['staging']]);
    $metrics = releasesApp($team, ['name' => 'metrics', 'project_id' => $other->id, 'current_release' => '20260913100000']);
    $blog = releasesApp($team, ['name' => 'blog', 'current_release' => '20260913130000']);
    releasesApp(Team::factory()->create(), ['name' => 'theirs']);
    $shopLive = releasesShipped($shop, '20260913120000', hoursAgo: 2, attributes: ['tag' => 'v1.2.0']);
    releasesShipped($shop, '20260913110000', hoursAgo: 3);
    $metricsLive = releasesWentLive($metrics, '20260913100000', minutesAgo: 240);
    $blogLive = releasesShipped($blog, '20260913130000', hoursAgo: 1);

    $this->actingAs(releasesMember($team))
        ->get(route('releases.index'))
        ->assertOk()
        ->assertInertia(fn($page) => $page
            ->component('releases/Overview')
            ->where('groups', [
                ['name' => 'Analytics', 'apps' => [releasesRow($metrics, $metricsLive)]],
                ['name' => 'Storefront', 'apps' => [releasesRow($shop, $shopLive), releasesRow($preview)]],
                ['name' => null, 'apps' => [releasesRow($blog, $blogLive)]],
            ]));
});

test('a project chosen on the releases list keeps only its apps, and a narrowed member sees only what is shared', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->for($team)->create(['name' => 'Storefront']);
    $shop = releasesApp($team, ['name' => 'shop', 'project_id' => $project->id, 'tags' => ['production']]);
    $blog = releasesApp($team, ['name' => 'blog']);
    $member = releasesMember($team);
    $narrowed = releasesMember($team, TeamRole::Admin);
    $team->members()->updateExistingPivot($narrowed->id, ['sees_everything' => false]);
    app(TeamAccess::class)->grant($team, $narrowed, $blog);

    $this->actingAs($member)
        ->get(route('releases.index', ['project' => $project->id]))
        ->assertInertia(fn($page) => $page->where('groups', [['name' => 'Storefront', 'apps' => [releasesRow($shop, query: ['project' => $project->handle])]]])->where('scope', (string) $project->handle));

    $this->actingAs($narrowed->fresh())
        ->get(route('releases.index'))
        ->assertInertia(fn($page) => $page->where('groups', [['name' => null, 'apps' => [releasesRow($blog)]]]));
});

test('with no apps the releases list is empty', function (bool $hasTeam) {
    $user = User::factory()->create();

    if ($hasTeam) {
        Team::factory()->create()->members()->attach($user, ['role' => TeamRole::Owner->value]);
    }

    $this->actingAs($user)
        ->get(route('releases.index'))
        ->assertOk()
        ->assertInertia(fn($page) => $page
            ->component('releases/Overview')
            ->where('groups', [])
            ->where('scopes', []));
})->with(['a team with no apps' => true, 'no team' => false]);

test('releases are the successful deployments with a release, newest first, with their details', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260913120000']);
    $author = User::factory()->create(['name' => 'Grace Hopper']);
    releasesShipped($application, '20260912090000', hoursAgo: 29, attributes: ['commit_hash' => 'aaaaaaa1111111', 'commit_author' => null, 'triggered_by' => $author->id, 'branch' => null]);
    releasesShipped($application, '20260913120000', hoursAgo: 2, attributes: [
        'commit_hash' => '4f3c2b1a0e9d8c7b6a5f',
        'commit_message' => "  Ship the 2.4 checkout  \n\nTotals now include tax.",
        'commit_author' => 'Ada Lovelace',
        'tag' => 'v2.4.0',
        'tag_signed' => true,
        'branch' => 'release/2.4',
    ]);
    Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Failed, 'release' => '20260913130000', 'finished_at' => now()->subHour()]);

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertOk()
        ->assertInertia(fn($page) => $page
            ->component('releases/Index')
            ->has('releases', 2)
            ->where('releases.0', fn($release) => collect($release)->except('id')->all() === [
                'release' => '20260913120000',
                'directory' => 'releases/20260913-120000',
                'commit' => '4f3c2b1',
                'subject' => 'Ship the 2.4 checkout',
                'author' => 'Ada Lovelace',
                'tag' => 'v2.4.0',
                'signed' => true,
                'branch' => 'release/2.4',
                'when' => 'today 12:05',
                'full' => 'Sep 13, 2026 at 12:05 UTC',
                'current' => true,
                'on_disk' => true,
                'built_on' => null,
                'pin' => null,
            ])
            ->where('releases.1.author', 'Grace Hopper')
            ->where('releases.1.branch', 'main')
            ->where('releases.1.current', false));
});

test('only the newest five releases and the live one are still on disk', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260906000000']);

    foreach (range(6, 12) as $day) {
        releasesShipped($application, sprintf('202609%02d000000', $day), hoursAgo: (13 - $day) * 24);
    }

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page
            ->has('releases', 7)
            ->where('releases', fn($releases) => collect($releases)->pluck('on_disk', 'release')->all() === [
                '20260912000000' => true,
                '20260911000000' => true,
                '20260910000000' => true,
                '20260909000000' => true,
                '20260908000000' => true,
                '20260907000000' => false,
                '20260906000000' => true,
            ])
            ->where('releases.6.current', true));
});

test('an app is reported as rolled back when a rollback came after its last deploy that went live', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260912090000']);
    releasesShipped($application, '20260912090000', hoursAgo: 29);
    releasesShipped($application, '20260913120000', hoursAgo: 2);
    releasesRollback($application, 'application_rolled_back', minutesAgo: 30);

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page
            ->where('application.rolled_back', '20260912-090000')
            ->where('releases.0.current', false)
            ->where('releases.1.current', true));
});

test('a live release whose deploy failed is listed and marked current, and nothing claims a rollback', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260913130000']);
    releasesShipped($application, '20260912090000', hoursAgo: 29);
    releasesShipped($application, '20260913120000', hoursAgo: 2);
    releasesWentLive($application, '20260913130000', minutesAgo: 60);
    Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Failed, 'release' => '20260913140000', 'finished_at' => now()->subMinutes(5)]);

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page
            ->where('application.rolled_back', null)
            ->where('releases', fn($releases) => collect($releases)->map(fn($release) => [$release['release'], $release['current'], $release['on_disk']])->all() === [
                ['20260913130000', true, true],
                ['20260913120000', false, true],
                ['20260912090000', false, true],
            ]));
});

test('an app is not called rolled back unless its newest rollback started and came after its last live deploy', function (Closure $history) {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260912090000']);
    releasesShipped($application, '20260912090000', hoursAgo: 29);
    releasesShipped($application, '20260913120000', hoursAgo: 2);
    $history($application);

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page
            ->where('application.rolled_back', null)
            ->where('releases.1.current', true));
})->with([
    'no rollback at all' => [fn(Application $application) => null],
    'a rollback before the last deploy went live' => [fn(Application $application) => releasesRollback($application, 'application_rolled_back', minutesAgo: 3 * 60)],
    'a rollback before a failed deploy went live' => [function (Application $application): void {
        releasesRollback($application, 'application_rolled_back', minutesAgo: 30);
        releasesWentLive($application, '20260913130000', minutesAgo: 10);
    }],
    'a rollback whose processes did not start' => [fn(Application $application) => releasesRollback($application, 'rollback_processes_failed', minutesAgo: 30)],
    'a successful rollback followed by one that did not start' => [function (Application $application): void {
        releasesRollback($application, 'application_rolled_back', minutesAgo: 40);
        releasesRollback($application, 'rollback_processes_failed', minutesAgo: 30);
    }],
]);

test('a rollback where only a worker did not start is still called a rollback, because its release serves', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260912090000']);
    releasesShipped($application, '20260912090000', hoursAgo: 29);
    releasesShipped($application, '20260913120000', hoursAgo: 2);
    releasesRollback($application, 'rollback_worker_failed', minutesAgo: 30);

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page->where('application.rolled_back', '20260912-090000'));
});

test('rolling forward again onto the release that went live last is not called a rollback', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260913120000']);
    releasesShipped($application, '20260912090000', hoursAgo: 29);
    releasesShipped($application, '20260913120000', hoursAgo: 2);
    releasesRollback($application, 'application_rolled_back', minutesAgo: 60);
    releasesRollback($application, 'application_rolled_back', minutesAgo: 30, to: '20260913120000');

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page
            ->where('application.rolled_back', null)
            ->where('releases.0.current', true));
});

test('rolling back from a live release that did not start is called a rollback', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260913120000']);
    releasesShipped($application, '20260913120000', hoursAgo: 2);
    releasesWentLive($application, '20260913130000', minutesAgo: 60);
    releasesRollback($application, 'application_rolled_back', minutesAgo: 30, to: '20260913120000');

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page
            ->where('application.rolled_back', '20260913-120000')
            ->has('releases', 1)
            ->where('releases.0.current', true));
});

test('an application on its newest release is not rolled back', function (?string $current) {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => $current]);
    releasesShipped($application, '20260912090000', hoursAgo: 29);
    releasesShipped($application, '20260913120000', hoursAgo: 2);

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page
            ->where('application.rolled_back', null)
            ->where('releases.0.current', true));
})->with(['recorded' => '20260913120000', 'never recorded' => null]);

test('releases come twenty to a page, and an older page still knows which release is live and which are on disk', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['current_release' => '20260912220000']);

    foreach (range(1, 22) as $hour) {
        releasesShipped($application, sprintf('20260912%02d0000', $hour), hoursAgo: 30 - $hour);
    }

    $member = releasesMember($team);

    $this->actingAs($member)
        ->get(releasesUrl($application))
        ->assertInertia(fn($page) => $page
            ->has('releases', 20)
            ->where('releases.0.release', '20260912220000')
            ->where('releases.0.current', true)
            ->where('releases.4.on_disk', true)
            ->where('releases.5.on_disk', false)
            ->where('pages.total', 22)
            ->where('pages.older', releasesUrl($application, ['page' => 2])));

    $this->actingAs($member)
        ->get(releasesUrl($application, ['page' => 2]))
        ->assertInertia(fn($page) => $page
            ->has('releases', 2)
            ->where('releases.0.release', '20260912020000')
            ->where('releases.0.current', false)
            ->where('releases.0.on_disk', false)
            ->where('pages.newer', releasesUrl($application, ['page' => 1]))
            ->where('pages.older', null));
});

test('a releases page past the end goes to the last page', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team);
    releasesShipped($application, '20260912010000', hoursAgo: 3);

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application, ['page' => 4]))
        ->assertRedirect(releasesUrl($application, ['page' => 1]));
});

test('the page links the application, the list of every app and the app search, and no longer sends every app', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team, ['name' => 'Shop']);
    releasesApp($team, ['name' => 'Blog']);

    $this->actingAs(releasesMember($team))
        ->get(releasesUrl($application, ['rollback' => '20260912090000']))
        ->assertInertia(fn($page) => $page
            ->where('application.id', $application->id)
            ->where('application.server', 'web-1')
            ->where('application.href', route('servers.applications.show', [$application->server, $application]))
            ->where('application.deploy_href', route('servers.applications.deploy', [$application->server, $application]))
            ->where('application.rollback_href', route('servers.applications.rollback', [$application->server, $application]))
            ->missing('applications')
            ->missing('scopes')
            ->where('apps_href', route('releases.apps'))
            ->where('overview_href', route('releases.index'))
            ->where('rollback', '20260912090000')
            ->where('can.deploy', true));
});

test('the app search lists at most twenty apps in the order of the releases list, and says how many match', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->for($team)->create(['name' => 'Storefront']);
    $shop = releasesApp($team, ['name' => 'shop', 'project_id' => $project->id, 'tags' => ['production']]);

    foreach (range(1, 24) as $index) {
        releasesApp($team, ['name' => sprintf('app-%02d', $index)]);
    }

    releasesApp(Team::factory()->create(), ['name' => 'shop-theirs']);
    $member = releasesMember($team);

    $all = $this->actingAs($member)->getJson(route('releases.apps'))->assertOk()->json();

    expect($all['total'])->toBe(25)
        ->and($all['apps'])->toHaveCount(20)
        ->and($all['apps'][0])->toBe(['id' => $shop->id, 'name' => 'shop', 'server' => 'web-1', 'project' => 'Storefront', 'href' => releasesUrl($shop)])
        ->and($all['apps'][1]['name'])->toBe('app-01');

    $found = $this->actingAs($member)->getJson(route('releases.apps', ['q' => 'PRODUCTION']))->json();

    expect($found)->toBe(['apps' => [['id' => $shop->id, 'name' => 'shop', 'server' => 'web-1', 'project' => 'Storefront', 'href' => releasesUrl($shop)]], 'total' => 1]);
});

test("the app search shows a narrowed member only what is shared, and never another team's apps", function () {
    $team = Team::factory()->create();
    $blog = releasesApp($team, ['name' => 'blog']);
    releasesApp($team, ['name' => 'shop']);
    releasesApp(Team::factory()->create(), ['name' => 'blog-theirs']);
    $narrowed = releasesMember($team, TeamRole::Admin);
    $team->members()->updateExistingPivot($narrowed->id, ['sees_everything' => false]);
    app(TeamAccess::class)->grant($team, $narrowed, $blog);

    expect($this->actingAs($narrowed->fresh())->getJson(route('releases.apps', ['q' => 'b']))->json('apps.*.name'))->toBe(['blog']);
});

test('an app running an older release says so on the releases list, and one whose newest live release failed does not', function () {
    $team = Team::factory()->create();
    $back = releasesApp($team, ['name' => 'back', 'current_release' => '20260912090000']);
    $backLive = releasesShipped($back, '20260912090000', hoursAgo: 29);
    releasesShipped($back, '20260913120000', hoursAgo: 2);
    releasesRollback($back, 'application_rolled_back', minutesAgo: 30);
    $failed = releasesApp($team, ['name' => 'failed', 'current_release' => '20260913130000']);
    releasesShipped($failed, '20260912090000', hoursAgo: 29);
    $failedLive = releasesWentLive($failed, '20260913130000', minutesAgo: 60);
    $steady = releasesApp($team, ['name' => 'steady', 'current_release' => '20260913120000']);
    $steadyLive = releasesShipped($steady, '20260913120000', hoursAgo: 2);

    $this->actingAs(releasesMember($team))
        ->get(route('releases.index'))
        ->assertInertia(fn($page) => $page->where('groups', [['name' => null, 'apps' => [
            releasesRow($back, $backLive, rolledBack: true),
            releasesRow($failed, $failedLive),
            releasesRow($steady, $steadyLive),
        ]]]));
});

test('another team cannot see an applications releases', function () {
    $application = releasesApp(Team::factory()->create());

    $this->actingAs(releasesMember(Team::factory()->create(), TeamRole::Owner))
        ->get(releasesUrl($application))
        ->assertNotFound();
});

test('releases addressed through another server are a not found', function () {
    $team = Team::factory()->create();
    $application = releasesApp($team);
    $other = Server::factory()->for($team)->create();

    $this->actingAs(releasesMember($team, TeamRole::Owner))
        ->get(route('servers.applications.releases.index', [$other, $application]))
        ->assertNotFound();
});

test('the releases pages require authentication', function () {
    $application = releasesApp(Team::factory()->create());

    $this->get(route('releases.index'))->assertRedirect(route('login'));
    $this->get(releasesUrl($application))->assertRedirect(route('login'));
    $this->get(route('releases.apps'))->assertRedirect(route('login'));
});

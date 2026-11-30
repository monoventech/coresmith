<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DeploymentFailedNotification;
use App\Notifications\Mail\MailFonts;
use App\Notifications\ServerReachableNotification;
use App\Notifications\ServerUnreachableNotification;
use Database\Seeders\Support\MailPreviews;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\ViteException;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;

function emailLayoutAt(string $url): void
{
    config(['app.url' => $url]);
    URL::forceRootUrl($url);
    URL::forceScheme((string) parse_url($url, PHP_URL_SCHEME));
}

/**
 * @return array{html: string, text: string}
 */
function emailLayoutRender(MailMessage $message): array
{
    return [
        'html' => (string) $message->render(),
        'text' => (string) app(Markdown::class)->renderText($message->markdown, $message->data()),
    ];
}

function emailLayoutFailedDeploy(): Deployment
{
    $team = Team::factory()->create(['name' => 'Northwind']);
    $server = Server::factory()->for($team)->create(['name' => 'web-1']);
    $application = Application::factory()->for($team)->for($server)->create(['name' => 'shop']);

    return Deployment::factory()->for($application)->create([
        'status' => DeploymentStatus::Failed,
        'branch' => 'main',
        'commit_hash' => '4f9c2a1d8e7b6a5f4e3d2c1b0a9f8e7d6c5b4a39',
        'commit_message' => "Show the delivery date at checkout\n\nCloses #212",
        'commit_author' => 'Grace Hopper',
        'log' => "[14:02:01] clone: fetching main\n[14:02:40] build: npm run build",
    ]);
}

test('every email opens with the lockup for light and dark, linked to Coresmith', function () {
    emailLayoutAt('https://coresmith.example');
    $server = Server::factory()->create(['name' => 'web-1']);

    ['html' => $html] = emailLayoutRender((new ServerReachableNotification($server, '5 minutes'))->toMail(User::factory()->create()));

    expect($html)->toMatch('~<a href="https://coresmith.example"[^>]*>\s*<img class="logo-light" src="https://coresmith.example/coresmith-lockup-on-light.png"[^>]*alt="Coresmith"~')
        ->toMatch('~<img class="logo-dark" src="https://coresmith.example/coresmith-lockup-on-dark.png"[^>]*alt="Coresmith"[^>]*style="display: none;~')
        ->toContain('<meta name="color-scheme" content="light dark">')
        ->toContain('@media (prefers-color-scheme: dark)');
});

test('the lockups the emails show are the brand kit files, in public', function (string $file) {
    $path = public_path($file);

    expect(is_file($path))->toBeTrue()
        ->and(getimagesize($path))->toMatchArray([0 => 1200, 1 => 193, 'mime' => 'image/png']);
})->with(['coresmith-lockup-on-light.png', 'coresmith-lockup-on-dark.png']);

test('every email links only to the address Coresmith runs at, never to a local one', function () {
    emailLayoutAt('https://coresmith.example');

    foreach (MailPreviews::all() as $name => [$notification, $notifiable]) {
        ['html' => $html, 'text' => $text] = emailLayoutRender($notification->toMail($notifiable));

        preg_match_all('~(?:href|src)="([^"]+)"|url\(\'([^\']+)\'\)~', $html, $attributes);
        preg_match_all('~https?://\S+~', $text, $plain);
        $targets = array_values(array_filter([...$attributes[1], ...$attributes[2], ...$plain[0]]));

        expect($targets)->not->toBeEmpty();

        foreach ($targets as $target) {
            expect($target)->toMatch('~^https://coresmith\.example(/|$)~', "{$name} links to {$target}");
        }

        expect($html . $text)->not->toMatch('~localhost|127\.0\.0\.1|\[::1\]~i', "{$name} names a local address");
    }
});

test('no email opens with a stock greeting or closes with a stock sign-off', function () {
    foreach (MailPreviews::all() as $name => [$notification, $notifiable]) {
        ['html' => $html, 'text' => $text] = emailLayoutRender($notification->toMail($notifiable));

        expect($html . $text)->not->toContain('Hello!')
            ->not->toContain('Whoops!')
            ->not->toContain('Regards,')
            ->not->toContain('All rights reserved')
            ->not->toContain('trouble clicking')
            ->not->toContain('—')
            ->and($html)->toMatch('~<h1[^>]*>[^<]+</h1>~', "{$name} has no headline")
            ->and($html)->toMatch('~<div class="preview"[^>]*>[^<&]+~', "{$name} has no inbox preview");
    }
});

test('every email Coresmith sends is in the previews', function () {
    $previewed = collect(MailPreviews::all())->map(fn(array $preview): string => $preview[0]::class)->unique()->values();

    $sent = collect(File::files(app_path('Notifications')))
        ->map(fn(SplFileInfo $file): string => 'App\\Notifications\\' . $file->getFilenameWithoutExtension())
        ->filter(fn(string $class): bool => class_exists($class) && method_exists($class, 'toMail'))
        ->values();

    expect($sent)->not->toBeEmpty()
        ->and($sent->diff($previewed)->values()->all())->toBe([])
        ->and($previewed->all())->toContain(VerifyEmail::class, ResetPassword::class);
});

test('text a server or repository sends cannot become a link or markup in an email', function () {
    emailLayoutAt('https://coresmith.example');
    $server = Server::factory()->create(['name' => 'web-1']);

    ['html' => $html] = emailLayoutRender((new ServerUnreachableNotification($server, 'Sign in again at [the Coresmith page](https://evil.example/login) <img src=x>'))->toMail(new User));

    expect($html)->not->toContain('href="https://evil.example')
        ->not->toContain('<img src=x>')
        ->toContain('[the Coresmith page](https://evil.example/login)');
});

test('an alert says why it came and links to that team\'s notification settings', function () {
    emailLayoutAt('https://coresmith.example');
    $team = Team::factory()->create(['name' => 'Northwind']);
    $server = Server::factory()->for($team)->create(['name' => 'web-1']);

    ['html' => $html, 'text' => $text] = emailLayoutRender((new ServerReachableNotification($server, '5 minutes'))->toMail(new User));

    expect($text)->toContain("You get alerts about Northwind's servers and apps.")
        ->toContain("Choose which emails you get: https://coresmith.example/{$team->slug}/settings/notifications")
        ->and($html)->toContain("href=\"https://coresmith.example/{$team->slug}/settings/notifications\"");
});

test('a failed deploy says it always goes to the team, and offers no setting to turn it off', function () {
    emailLayoutAt('https://coresmith.example');

    ['text' => $text] = emailLayoutRender((new DeploymentFailedNotification(emailLayoutFailedDeploy()))->toMail(new User));

    expect($text)->toContain('Coresmith emails everyone on Northwind who can see an app when its deploy fails.')
        ->not->toContain('Choose which emails you get');
});

test('the text part carries the trail, the headline, the facts and the link', function () {
    emailLayoutAt('https://coresmith.example');

    ['html' => $html, 'text' => $text] = emailLayoutRender((new DeploymentFailedNotification(emailLayoutFailedDeploy()))->toMail(new User));

    expect($text)->toContain("Northwind / web-1 / shop\n")
        ->toContain('# shop failed to deploy')
        ->toContain("Commit: 4f9c2a1\nMessage: Show the delivery date at checkout\nAuthor: Grace Hopper\nBranch: main")
        ->toContain('Read the log: https://coresmith.example/')
        ->toContain('Sent by Coresmith at coresmith.example')
        ->and($html)->toContain('<span class="dot dot-danger"')
        ->toMatch('~<th class="fact-label" scope="row"[^>]*>Commit</th>\s*<td class="fact-value fact-code"[^>]*>4f9c2a1</td>~');
});

test('the headline face loads from the build when there is one', function () {
    Vite::shouldReceive('isRunningHot')->andReturn(false);
    Vite::shouldReceive('asset')->with(MailFonts::DISPLAY)->andReturn('https://coresmith.example/build/assets/BespokeSlab-Variable-abc.woff2');
    $server = Server::factory()->create(['name' => 'web-1']);

    ['html' => $html] = emailLayoutRender((new ServerReachableNotification($server, '5 minutes'))->toMail(new User));

    expect($html)->toContain("@font-face { font-family: 'Bespoke Slab'; src: url('https://coresmith.example/build/assets/BespokeSlab-Variable-abc.woff2')");
});

test('the headline face is left out when there is no build to load it from', function (bool $hot) {
    Vite::shouldReceive('isRunningHot')->andReturn($hot);
    Vite::shouldReceive('asset')->andThrow(new ViteException('Unable to locate file in Vite manifest.'));
    $server = Server::factory()->create(['name' => 'web-1']);

    ['html' => $html] = emailLayoutRender((new ServerReachableNotification($server, '5 minutes'))->toMail(new User));

    expect(MailFonts::display())->toBeNull()
        ->and($html)->not->toContain('@font-face');
})->with(['a dev server running' => true, 'no manifest entry' => false]);

test('the previews command writes every email as html and text, and keeps none of its records', function () {
    $path = storage_path('framework/testing/mail-previews-' . Str::random(8));
    $users = User::query()->count();

    $this->artisan('coresmith:mail-previews', ['--path' => $path])->assertSuccessful();

    $written = json_decode((string) File::get("{$path}/previews.json"), true);

    expect(User::query()->count())->toBe($users)
        ->and($written['deploy-failed'] ?? null)->toBe('shop failed to deploy, nothing changed')
        ->and(collect(array_keys($written))->every(fn(string $name): bool => File::exists("{$path}/{$name}.html") && File::exists("{$path}/{$name}.txt")))->toBeTrue()
        ->and(array_keys($written))->toBe(array_keys(MailPreviews::all()));

    File::deleteDirectory($path);
});

test('the previews command refuses to run in production', function () {
    app()->detectEnvironment(fn(): string => 'production');

    $this->artisan('coresmith:mail-previews')->assertFailed();
});

<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DeploymentFailedNotification;
use App\Notifications\Mail\Bar;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\MailFonts;
use App\Notifications\Mail\Step;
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

/**
 * @return array<string, string>
 */
function emailLayoutStyles(?DOMNode $node): array
{
    $style = $node instanceof DOMElement ? $node->getAttribute('style') : '';

    return collect(explode(';', $style))
        ->map(fn(string $declaration): array => array_map(trim(...), explode(':', $declaration, 2)))
        ->filter(fn(array $pair): bool => count($pair) === 2 && $pair[0] !== '')
        ->mapWithKeys(fn(array $pair): array => [strtolower($pair[0]) => $pair[1]])
        ->all();
}

function emailLayoutPage(MailMessage $message): DOMXPath
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8"?>' . emailLayoutRender($message)['html'], LIBXML_NOERROR | LIBXML_NOWARNING);

    return new DOMXPath($document);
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
        'log' => "[14:02:01] clone: fetching main\n[14:02:12] deps: composer install\n[14:02:58] build: npm run build\n[14:03:25] deploy failed. the current release is untouched.",
    ]);
}

test('every email opens with a dark header that holds the logo, what it is about and the headline', function () {
    emailLayoutAt('https://coresmith.example');

    $page = emailLayoutPage((new DeploymentFailedNotification(emailLayoutFailedDeploy()))->toMail(new User));
    $header = $page->query('//td[contains(@class, "header-cell")]')->item(0);

    expect($page->query('//img')->length)->toBe(1)
        ->and($page->query('.//a[@href="https://coresmith.example"]/img/@src', $header)->item(0)?->nodeValue)->toBe('https://coresmith.example/coresmith-email-header-lockup.png')
        ->and($page->query('.//img/@alt', $header)->item(0)?->nodeValue)->toBe('Coresmith')
        ->and(trim((string) $page->query('.//p[contains(@class, "trail")]', $header)->item(0)?->textContent))->toBe('Northwind / web-1 / shop')
        ->and($page->query('.//p/span[contains(@class, "dot-danger")]', $header)->length)->toBe(1)
        ->and(trim((string) $page->query('.//h1', $header)->item(0)?->textContent))->toBe('shop failed to deploy')
        ->and($page->query('//h1')->length)->toBe(1);
});

test('a domain in a headline stays whole, and splits only at its dots when a line cannot hold it', function (string $subject, string $headline) {
    ['html' => $html] = emailLayoutRender((new CoresmithMail)->subject($subject)->line('One sentence.'));

    expect(str_replace('</wbr>', '', $html))->toMatch('~<h1[^>]*>' . preg_quote($headline, '~') . '</h1>~');
})->with([
    'a domain' => ['The certificate for shop.northwind.example has expired', 'The certificate for <span class="domain" style="display: inline-block;">shop.<wbr>northwind.<wbr>example</span> has expired'],
    'a version' => ["Coresmith couldn't update to v0.8.46", "Coresmith couldn't update to v0.8.46"],
    'markup in a name' => ['<b>shop</b>.example isn\'t answering', '&lt;b&gt;shop&lt;/b&gt;.example isn\'t answering'],
]);

test('the header is one fill with no border, so a mail app that darkens emails cannot outline it', function () {
    $styles = emailLayoutStyles(emailLayoutPage((new ServerReachableNotification(Server::factory()->create(), '5 minutes'))->toMail(new User))->query('//td[contains(@class, "header-cell")]')->item(0));

    expect($styles['background-color'] ?? null)->toBe('#1b1613')
        ->and(collect($styles)->keys()->filter(fn(string $property): bool => str_starts_with($property, 'border') && $property !== 'border-radius')->values()->all())->toBe([]);
});

test('the header logo sits on an opaque panel of the header, so a mail app that inverts the header cannot hide it', function () {
    $path = public_path('coresmith-email-header-lockup.png');

    expect(is_file($path))->toBeTrue('coresmith-email-header-lockup.png is missing from public');

    $image = imagecreatefrompng($path);
    $rgba = function (int $x, int $y) use ($image): array {
        $colour = imagecolorsforindex($image, imagecolorat($image, $x, $y));

        return [$colour['red'], $colour['green'], $colour['blue'], $colour['alpha']];
    };

    expect(getimagesize($path))->toMatchArray([0 => 384, 1 => 102, 'mime' => 'image/png'])
        ->and($rgba(0, 0)[3])->toBe(127)
        ->and($rgba(8, 51))->toBe([27, 22, 19, 0])
        ->and($rgba(192, 4))->toBe([27, 22, 19, 0])
        ->and(min(array_slice($rgba(27, 51), 0, 3)))->toBeGreaterThan(180);
});

test('the lockups of earlier emails stay in public for the ones already sent', function (string $file, int $width, int $height) {
    $path = public_path($file);

    expect(is_file($path))->toBeTrue()
        ->and(getimagesize($path))->toMatchArray([0 => $width, 1 => $height, 'mime' => 'image/png']);
})->with([
    ['coresmith-lockup-on-light.png', 1200, 193],
    ['coresmith-lockup-on-dark.png', 1200, 193],
    ['coresmith-email-lockup-light.png', 540, 138],
    ['coresmith-email-lockup-dark.png', 540, 138],
]);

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

test('every button is one fill sized by its padding, so a mail app that darkens emails recolours all of it', function () {
    $buttons = 0;

    foreach (MailPreviews::all() as $name => [$notification, $notifiable]) {
        ['html' => $html] = emailLayoutRender($notification->toMail($notifiable));

        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        foreach ($xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " button ")]') ?: [] as $link) {
            $buttons++;
            $own = emailLayoutStyles($link);
            $cell = emailLayoutStyles($xpath->query('ancestor::td[1]', $link)?->item(0));

            $borders = collect($own)->keys()->filter(fn(string $property): bool => str_starts_with($property, 'border') && $property !== 'border-radius');

            expect($borders->values()->all())->toBe([], "{$name} pads its button with borders")
                ->and($own['padding'] ?? null)->toBe('12px 20px', "{$name} sizes its button without padding")
                ->and($own['background-color'] ?? null)->toBe('#c05008')
                ->and($cell['background-color'] ?? null)->toBe('#c05008', "{$name} leaves the cell behind its button unfilled")
                ->and($cell['mso-padding-alt'] ?? null)->toBe('12px 20px', "{$name} gives Outlook no padding for its button");
        }
    }

    expect($buttons)->toBeGreaterThan(20);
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
            ->and($html)->toMatch('~<h1[^>]*>(?:[^<]|</?(?:wbr|span)[^>]*>)+</h1>~', "{$name} has no headline")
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

test('the text part carries the trail, the headline, the row, the commit and the link', function () {
    emailLayoutAt('https://coresmith.example');

    ['text' => $text] = emailLayoutRender((new DeploymentFailedNotification(emailLayoutFailedDeploy()))->toMail(new User));

    expect($text)->toStartWith("Northwind / web-1 / shop\n\n# shop failed to deploy\n\nIt failed while building assets on web-1.")
        ->toContain("\n\nClone release: Done in 11s\nInstall dependencies: Done in 46s\nBuild assets: Failed after 27s\nRun migrations: Skipped\nHealth check: Skipped\nGo live: Skipped\n\n")
        ->toContain("Commit: 4f9c2a1\nMessage: Show the delivery date at checkout\nAuthor: Grace Hopper\nBranch: main")
        ->toContain('Read the log: https://coresmith.example/')
        ->toEndWith("Sent by Coresmith at coresmith.example\n");
});

test('a failed deploy shows its steps under the first sentence, then the commit and the button', function () {
    $page = emailLayoutPage((new DeploymentFailedNotification(emailLayoutFailedDeploy()))->toMail(new User));
    $words = fn(string $path): array => array_map(fn(DOMNode $node): string => trim($node->textContent), iterator_to_array($page->query($path)));

    expect($words('//table[contains(@class, "steps")]//p[contains(@class, "step-name")]'))->toBe(['Clone release', 'Install dependencies', 'Build assets', 'Run migrations', 'Health check', 'Go live'])
        ->and($words('//table[contains(@class, "steps")]//p[contains(@class, "step-status")]'))->toBe(['Done in 11s', 'Done in 46s', 'Failed after 27s', 'Skipped', 'Skipped', 'Skipped'])
        ->and($words('//p[contains(@class, "commit")]'))->toBe(['4f9c2a1 Show the delivery date at checkout', 'Grace Hopper on main'])
        ->and($words('//td[contains(@class, "body-cell")]/*[1]')[0])->toStartWith('It failed while building assets on web-1.')
        ->and($page->query('//td[contains(@class, "body-cell")]/*[2][self::table and contains(@class, "row")]')->length)->toBe(1)
        ->and($page->query('//td[contains(@class, "body-cell")]/*[last()][self::table and contains(@class, "action")]')->length)->toBe(1);
});

test('more than six steps go on two lines of the same width', function () {
    $page = emailLayoutPage((new CoresmithMail)->subject('web-1 is ready')->steps(Step::upTo(range('a', 'h'), null)));

    $widths = collect(iterator_to_array($page->query('//table[contains(@class, "steps")]//td[contains(@class, "step")]/@width')))->map(fn(DOMNode $width): string => $width->nodeValue);

    expect($page->query('//table[contains(@class, "steps")]//tr')->length)->toBe(2)
        ->and($page->query('//table[contains(@class, "steps")]//tr[1]/td[contains(@class, "step")]')->length)->toBe(4)
        ->and($widths)->toHaveCount(8)
        ->and($widths->unique()->all())->toBe(['24.18%']);
});

test('an uneven number of steps keeps the columns of the line above', function () {
    $page = emailLayoutPage((new CoresmithMail)->subject('Queue worker turned on')->steps(Step::upTo(range('a', 'g'), null)));

    expect($page->query('//table[contains(@class, "steps")]//tr[1]/td[contains(@class, "step")]')->length)->toBe(4)
        ->and($page->query('//table[contains(@class, "steps")]//tr[2]/td[contains(@class, "step")]')->length)->toBe(3)
        ->and($page->query('//table[contains(@class, "steps")]//tr[2]/td[contains(@class, "step")]/@width')->item(0)?->nodeValue)->toBe('24.18%');
});

test('a bar shows its sentence, one block per segment, its ends and its key', function () {
    $bar = new Bar('88% used', [Fill::Used, Fill::Used, Fill::Warning, Fill::Empty, Fill::Stop], 'Alerts start at 80%', 'Deploys stop at 95%', 'Each bar is 5% of the disk.', ['88% used', 'Alerts start at 80%', 'Deploys stop at 95%']);
    $message = (new CoresmithMail)->subject("web-1's disk is 88% full")->bar($bar);
    $page = emailLayoutPage($message);
    $row = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $page->query('//table[contains(@class, "row")]')->item(0)?->textContent));

    expect($page->query('//table[contains(@class, "bar")]//div[contains(@class, "fill")]')->length)->toBe(5)
        ->and($page->query('//table[contains(@class, "bar")][@aria-hidden="true"]')->length)->toBe(1)
        ->and($row)->toBe('88% used Alerts start at 80% Deploys stop at 95% Each bar is 5% of the disk.')
        ->and(emailLayoutRender($message)['text'])->toContain("88% used\nAlerts start at 80%\nDeploys stop at 95%\n");
});

test('facts put the value over its label', function () {
    $message = (new CoresmithMail)->subject('Send invoices failed')->fact('Exit code', 1, fill: Fill::Danger)->fact('Ran for', '4 seconds')->fact('Last ran', null)->fact('Address', '203.0.113.10', code: true);
    $page = emailLayoutPage($message);
    $words = fn(string $path): array => array_map(fn(DOMNode $node): string => trim($node->textContent), iterator_to_array($page->query($path)));

    expect($words('//p[contains(@class, "fact-value")]'))->toBe(['1', '4 seconds', '203.0.113.10'])
        ->and($words('//p[contains(@class, "fact-label")]'))->toBe(['Exit code', 'Ran for', 'Address'])
        ->and($page->query('//td[1]/div[contains(@class, "fill-danger")]')->length)->toBe(1)
        ->and($page->query('//p[contains(@class, "fact-value") and contains(@class, "code")]')->length)->toBe(1)
        ->and(emailLayoutRender($message)['text'])->toContain("Exit code: 1\nRan for: 4 seconds\nAddress: 203.0.113.10\n");
});

test('every email has one row of its own data', function () {
    foreach (MailPreviews::all() as $name => [$notification, $notifiable]) {
        $page = emailLayoutPage($notification->toMail($notifiable));

        expect($page->query('//table[contains(concat(" ", @class, " "), " row ")]')->length)->toBe(1, "{$name} has no row, or more than one");
    }
});

test('every bar is a filled block, never a border, so a mail app that darkens emails keeps its colour', function () {
    foreach (MailPreviews::all() as $name => [$notification, $notifiable]) {
        $page = emailLayoutPage($notification->toMail($notifiable));

        foreach ($page->query('//div[contains(concat(" ", @class, " "), " fill ")]') as $fill) {
            $styles = emailLayoutStyles($fill);

            expect($styles['background-color'] ?? null)->toMatch('/^#[0-9a-f]{6}$/', "{$name} has a bar with no fill")
                ->and(collect($styles)->keys()->filter(fn(string $property): bool => str_starts_with($property, 'border') && $property !== 'border-radius')->values()->all())->toBe([], "{$name} draws a bar with a border");
        }
    }
});

test('an email from a package that uses Laravel\'s own message still gets the header', function () {
    emailLayoutAt('https://coresmith.example');

    $page = emailLayoutPage((new MailMessage)->subject('Ada invited you to Coresmith Cloud')->line('Deploy your apps to your own servers.')->action('Create your account', 'https://coresmith.example/register')->line('The link works once.'));

    expect(trim((string) $page->query('//td[contains(@class, "header-cell")]//h1')->item(0)?->textContent))->toBe('Ada invited you to Coresmith Cloud')
        ->and($page->query('//p[contains(@class, "trail")]')->length)->toBe(0)
        ->and($page->query('//table[contains(concat(" ", @class, " "), " row ")]')->length)->toBe(0);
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

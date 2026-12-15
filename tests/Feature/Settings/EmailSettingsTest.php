<?php

declare(strict_types=1);

use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\InstanceSetting;
use App\Models\Team;
use App\Models\User;
use App\Notifications\TestEmailNotification;
use App\Services\Mail\MailFailure;
use App\Services\Mail\MailServer;
use App\Services\Mail\SavedMailServer;
use App\Services\Teams\TeamInvitations;
use App\Support\Mailer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\Support\CloudBilling;
use Tests\Support\FakeMailServer;

function emailSettingsUser(TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    Team::factory()->create()->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function emailSettingsForm(array $overrides = []): array
{
    return [
        'host' => '127.0.0.1',
        'port' => 587,
        'username' => 'coresmith',
        'password' => 'a-mail-password',
        'from' => 'coresmith@example.com',
        ...$overrides,
    ];
}

function emailSettingsSave(array $overrides = []): MailServer
{
    $server = new MailServer(...emailSettingsForm($overrides));
    SavedMailServer::save($server);

    return $server;
}

beforeEach(function () {
    config(['mail.default' => 'log', 'app.url' => 'https://coresmith.example.com']);
});

test('an owner sets up email once a test goes through, and the password stays sealed', function () {
    $server = FakeMailServer::start();
    $owner = emailSettingsUser();

    $this->actingAs($owner)
        ->from(route('settings.general'))
        ->put(route('settings.email.update'), emailSettingsForm(['port' => $server->port]))
        ->assertRedirect(route('settings.general'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', "Saved. A test email is on its way to {$owner->email}.");

    $stored = (string) DB::table('instance_settings')->where('key', SavedMailServer::SETTING)->value('value');
    $logged = json_encode(DB::table('activity_log')->where('description', 'email_set_up')->first());

    expect(SavedMailServer::get())->toEqual(new MailServer('127.0.0.1', $server->port, 'coresmith', 'a-mail-password', 'coresmith@example.com'))
        ->and($stored)->not->toContain('a-mail-password')
        ->and($logged)->toContain("127.0.0.1:{$server->port}")->not->toContain('a-mail-password')
        ->and($server->commands())->toContain('AUTH PLAIN ' . base64_encode("coresmith\0coresmith\0a-mail-password"), 'MAIL FROM:<coresmith@example.com>', "RCPT TO:<{$owner->email}>")
        ->and($server->mails())->toHaveCount(1)
        ->and($server->mails()[0])->toContain('Subject: Coresmith can send email');
});

test("settings that don't work are refused under the field to fix, and nothing is saved", function (string $refuses, string $field, string $reason) {
    $server = FakeMailServer::start($refuses);

    $this->actingAs(emailSettingsUser())
        ->put(route('settings.email.update'), emailSettingsForm(['port' => $server->port]))
        ->assertSessionHasErrors([$field => $reason]);

    expect(SavedMailServer::get())->toBeNull()
        ->and(SavedMailServer::failure())->toBeNull()
        ->and($server->mails())->toBe([]);
})->with([
    'a wrong password' => ['AUTH', 'password', '127.0.0.1 refused this username and password. Some providers want an app password or an API key here.'],
    'an address it may not send from' => ['MAIL', 'from', "127.0.0.1 refused the email. It said: 550 5.7.1 That address isn't allowed"],
]);

test('a closed port and a name nobody owns are refused too', function () {
    $server = FakeMailServer::start();
    $server->stop();
    $owner = emailSettingsUser();

    $this->actingAs($owner)->put(route('settings.email.update'), emailSettingsForm(['port' => $server->port]))
        ->assertSessionHasErrors(['port' => "127.0.0.1 isn't taking connections on port {$server->port}. Most providers use 587 or 465."]);
    $this->actingAs($owner)->put(route('settings.email.update'), emailSettingsForm(['host' => 'Smtp.Nobody.Invalid']))
        ->assertSessionHasErrors(['host' => "Coresmith can't find smtp.nobody.invalid. Check the spelling."]);

    expect(SavedMailServer::get())->toBeNull();
});

test('an address the mail server cannot carry is refused, not an error page', function () {
    $server = FakeMailServer::start();

    $this->actingAs(emailSettingsUser())
        ->put(route('settings.email.update'), emailSettingsForm(['port' => $server->port, 'from' => 'josé@example.com']))
        ->assertSessionHasErrors(['from' => "127.0.0.1 can't send to or from an address with accented letters. Use one without them."]);

    expect(SavedMailServer::get())->toBeNull();
});

test('changing the server is logged as a change', function () {
    Notification::fake();
    $owner = emailSettingsUser();

    $this->actingAs($owner)->put(route('settings.email.update'), emailSettingsForm())->assertSessionHasNoErrors();
    $this->actingAs($owner)->put(route('settings.email.update'), emailSettingsForm(['port' => 465]))->assertSessionHasNoErrors();
    $this->actingAs($owner)->delete(route('settings.email.destroy'));

    expect(DB::table('activity_log')->where('causer_id', $owner->id)->orderBy('id')->pluck('description')->all())->toBe(['email_set_up', 'email_changed', 'email_turned_off']);
});

test('what was saved before stays when a change does not work', function () {
    $kept = emailSettingsSave();
    $server = FakeMailServer::start('AUTH');

    $this->actingAs(emailSettingsUser())->put(route('settings.email.update'), emailSettingsForm(['port' => $server->port, 'password' => 'wrong']))->assertSessionHasErrors('password');

    expect(SavedMailServer::get())->toEqual($kept)
        ->and(SavedMailServer::failure())->toBeNull();
});

test('each field says what to enter', function (array $change, string $field, string $message) {
    Notification::fake();

    $this->actingAs(emailSettingsUser())->put(route('settings.email.update'), emailSettingsForm($change))->assertSessionHasErrors([$field => $message]);

    Notification::assertNothingSent();
})->with([
    'no server' => [['host' => ''], 'host', "Enter your provider's mail server, like smtp.example.com."],
    'a link for a server' => [['host' => 'https://smtp.example.com'], 'host', "That doesn't look like a mail server. Try smtp.example.com."],
    'a server with its port' => [['host' => 'smtp.example.com:587'], 'host', "That doesn't look like a mail server. Try smtp.example.com."],
    'a port that is not one' => [['port' => 'smtp'], 'port', 'Enter a port between 1 and 65535. Most providers use 587.'],
    'a port out of range' => [['port' => 70000], 'port', 'Enter a port between 1 and 65535. Most providers use 587.'],
    'a username alone' => [['password' => ''], 'password', 'Enter the password for this username.'],
    'a name to send from' => [['from' => 'Coresmith'], 'from', 'Enter the address Coresmith sends from, like coresmith@example.com.'],
]);

test('a saved password is kept while the server and username stay, and asked for again when either changes', function () {
    Notification::fake();
    emailSettingsSave(['host' => 'smtp.example.com']);
    $owner = emailSettingsUser();

    $this->actingAs($owner)->put(route('settings.email.update'), emailSettingsForm(['host' => 'smtp.example.com', 'port' => 465, 'password' => '', 'from' => 'ops@example.com']))->assertSessionHasNoErrors();

    expect(SavedMailServer::get())->toEqual(new MailServer('smtp.example.com', 465, 'coresmith', 'a-mail-password', 'ops@example.com'));

    foreach ([['host' => 'smtp.attacker.example'], ['host' => 'smtp.example.com', 'username' => 'someone-else']] as $change) {
        $this->actingAs($owner)->put(route('settings.email.update'), emailSettingsForm([...$change, 'password' => '']))
            ->assertSessionHasErrors(['password' => 'Enter the password again, since the server or username changed.']);
    }

    expect(SavedMailServer::get()?->host)->toBe('smtp.example.com');
});

test('a mail server without a sign-in needs no username or password', function () {
    $server = FakeMailServer::start();

    $this->actingAs(emailSettingsUser())->put(route('settings.email.update'), emailSettingsForm(['port' => $server->port, 'username' => '', 'password' => 'left over']))->assertSessionHasNoErrors();

    expect(SavedMailServer::get())->toEqual(new MailServer('127.0.0.1', $server->port, null, null, 'coresmith@example.com'))
        ->and(implode("\n", $server->commands()))->not->toContain('AUTH');
});

test('a mail server that wants a sign-in says so under the username', function () {
    $answer = new UnexpectedResponseException('Expected response code "250" but got code "530", with message "530-5.7.0 Authentication Required. For more information, go to\r\n530 5.7.0  https://support.google.com/accounts/troubleshooter/2402620".', 530);
    $failure = MailFailure::from($answer, new MailServer('smtp.gmail.com', 587, null, null, 'ada@example.com'));

    expect($failure->field)->toBe('username')
        ->and($failure->reason)->toBe('smtp.gmail.com needs a username and password.');
});

test('every email goes through the saved server, and a running worker follows a change at once', function () {
    $first = FakeMailServer::start();
    $second = FakeMailServer::start();
    $send = fn(string $subject) => Mail::raw('Hello.', fn($message) => $message->to('ada@example.com')->subject($subject));

    emailSettingsSave(['port' => $first->port]);
    $send('One');
    emailSettingsSave(['port' => $second->port, 'from' => 'ops@example.com']);
    $send('Two');
    SavedMailServer::forget();
    $send('Three');

    expect($first->mails())->toHaveCount(1)
        ->and($first->mails()[0])->toContain('Subject: One')->toContain('From: Coresmith <coresmith@example.com>')
        ->and($second->mails())->toHaveCount(1)
        ->and($second->mails()[0])->toContain('Subject: Two')->toContain('ops@example.com');
});

test('an email still goes out after the mail server dropped the connection', function () {
    $server = FakeMailServer::start();
    $send = fn() => Mail::raw('Hello.', fn($message) => $message->to('ada@example.com')->subject('Hello'));

    emailSettingsSave(['port' => $server->port]);
    $send();
    $server->stop();
    $back = FakeMailServer::start(port: $server->port);
    $send();

    expect($back->mails())->toHaveCount(1)
        ->and(SavedMailServer::failure())->toBeNull();
});

test('an email that fails later shows on the card until one goes through again', function () {
    $server = FakeMailServer::start();
    emailSettingsSave(['port' => $server->port]);
    $server->stop();
    $owner = emailSettingsUser();
    $reason = "127.0.0.1 isn't taking connections on port {$server->port}. Most providers use 587 or 465.";

    expect(fn() => $owner->notifyNow(new TestEmailNotification('x', 'y')))->toThrow(TransportException::class);

    $this->actingAs($owner)->get(route('settings.general'))->assertInertia(fn($page) => $page->where('email.state', 'saved')->where('email.failure', ['reason' => $reason, 'when' => null]));
    $this->travel(2)->days();
    $this->actingAs($owner)->get(route('settings.general'))->assertInertia(fn($page) => $page->where('email.failure.when', now()->subDays(2)->format('M j')));
    $this->actingAs($owner)->post(route('settings.email.test'))->assertSessionHas('error', $reason);

    $back = FakeMailServer::start(port: $server->port);

    $this->actingAs($owner)->post(route('settings.email.test'))->assertSessionHas('success', "A test email is on its way to {$owner->email}.");

    expect(SavedMailServer::failure())->toBeNull()
        ->and($back->mails())->toHaveCount(1);
});

test('the card shows what is set, and the username only to people who can change it', function () {
    $owner = emailSettingsUser();
    $admin = emailSettingsUser(TeamRole::Admin);
    $shown = fn(User $user): array => $this->actingAs($user)->get(route('settings.general'))->viewData('page')['props']['email'];
    $off = ['state' => 'off', 'host' => null, 'port' => null, 'username' => null, 'from' => null, 'failure' => null, 'in_file' => false];

    expect($shown($owner))->toBe($off)
        ->and($shown($admin))->toBe($off);

    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.file.example', 'mail.mailers.smtp.port' => 2525, 'mail.mailers.smtp.username' => 'from-the-file', 'mail.from.address' => 'file@example.com']);
    $file = ['state' => 'file', 'host' => 'smtp.file.example', 'port' => 2525, 'username' => 'from-the-file', 'from' => 'file@example.com', 'failure' => null, 'in_file' => true];

    expect($shown($owner))->toBe($file)
        ->and($shown($admin))->toBe([...$file, 'username' => null]);

    emailSettingsSave(['host' => 'smtp.example.com']);
    $saved = ['state' => 'saved', 'host' => 'smtp.example.com', 'port' => 587, 'username' => 'coresmith', 'from' => 'coresmith@example.com', 'failure' => null, 'in_file' => true];

    expect($shown($owner))->toBe($saved)
        ->and($shown($admin))->toBe([...$saved, 'username' => null]);
});

test('turning email off forgets the server, and says what sends email now', function (string $file, string $message, bool $delivers) {
    emailSettingsSave();
    config(['mail.default' => $file]);

    $this->actingAs(emailSettingsUser())->delete(route('settings.email.destroy'))->assertSessionHas('success', $message);

    expect(SavedMailServer::get())->toBeNull()
        ->and(InstanceSetting::get(SavedMailServer::SETTING))->toBeNull()
        ->and(Mailer::delivers())->toBe($delivers);
})->with([
    'nothing in the file' => ['log', 'Coresmith no longer sends email.', false],
    'settings in the file' => ['smtp', 'Done. Coresmith uses the email settings in its .env file again.', true],
]);

test('a test works with the settings in the file too', function () {
    $server = FakeMailServer::start();
    $owner = emailSettingsUser();

    $this->actingAs($owner)->post(route('settings.email.test'))->assertSessionHas('error', 'Set up email first.');

    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => $server->port, 'mail.from.address' => 'file@example.com']);

    $this->actingAs($owner)->post(route('settings.email.test'))->assertSessionHas('success');

    expect($server->commands())->toContain('MAIL FROM:<file@example.com>')
        ->and($server->mails()[0])->toContain("127.0.0.1:{$server->port}");
});

test("people who don't manage Coresmith can't change, test or turn off its email", function () {
    Notification::fake();
    $kept = emailSettingsSave();
    $admin = emailSettingsUser(TeamRole::Admin);

    $this->actingAs($admin)->put(route('settings.email.update'), emailSettingsForm(['host' => 'smtp.example.com']))->assertForbidden();
    $this->actingAs($admin)->post(route('settings.email.test'))->assertForbidden();
    $this->actingAs($admin)->delete(route('settings.email.destroy'))->assertForbidden();

    expect(SavedMailServer::get())->toEqual($kept);
    Notification::assertNothingSent();
});

test('Coresmith Cloud has no email settings, and never uses saved ones', function () {
    emailSettingsSave();
    CloudBilling::enable();
    $owner = User::query()->findOrFail(Team::factory()->subscribed(Plan::Business)->owned()->create()->owner_id);

    $this->actingAs($owner)->put(route('settings.email.update'), emailSettingsForm())->assertNotFound();
    $this->actingAs($owner)->post(route('settings.email.test'))->assertNotFound();
    $this->actingAs($owner)->delete(route('settings.email.destroy'))->assertNotFound();
    $this->actingAs($owner)->get(route('settings.general'))->assertInertia(fn($page) => $page->where('email', null));
    $this->actingAs($owner)->get(route('settings.notifications'))->assertInertia(fn($page) => $page->where('email_missing', null));

    expect(SavedMailServer::get())->toBeNull();
});

test('the notifications page says when nothing can arrive, until email is set up', function () {
    $owner = emailSettingsUser();
    $missing = fn(User $user): mixed => $this->actingAs($user)->get(route('settings.notifications'))->viewData('page')['props']['email_missing'];

    expect($missing($owner))->toBe(['can_set_up' => true])
        ->and($missing(emailSettingsUser(TeamRole::Developer)))->toBe(['can_set_up' => false]);

    emailSettingsSave();

    expect($missing($owner))->toBeNull();
});

test('with email set up, invitations are emailed instead of handed out as links', function () {
    expect(app(TeamInvitations::class)->offersLinks())->toBeTrue()
        ->and(Mailer::writesToLog())->toBeTrue();

    emailSettingsSave();

    expect(app(TeamInvitations::class)->offersLinks())->toBeFalse()
        ->and(Mailer::writesToLog())->toBeFalse();
});

test('settings sealed with another key count as not set up', function () {
    emailSettingsSave();
    InstanceSetting::put(SavedMailServer::SETTING, (string) json_encode(['password' => base64_encode(random_bytes(60))] + json_decode((string) InstanceSetting::get(SavedMailServer::SETTING), true)));

    expect(SavedMailServer::get())->toBeNull()
        ->and(Mailer::delivers())->toBeFalse();
});

test('a password only travels encrypted, except on this machine', function (string $host, ?string $username, bool $required) {
    expect((new MailServer($host, 587, $username, 'secret', 'coresmith@example.com'))->config()['require_tls'])->toBe($required);
})->with([
    'a provider' => ['smtp.example.com', 'coresmith', true],
    'a provider without a sign-in' => ['smtp.example.com', null, false],
    'this machine by name' => ['localhost', 'coresmith', false],
    'this machine by address' => ['127.0.0.1', 'coresmith', false],
    'a name that only looks like this machine' => ['127.example.com', 'coresmith', true],
    'another machine at home' => ['192.168.0.10', 'coresmith', true],
]);

test('every way a mail server fails reads as what to do', function (Throwable $exception, string $field, string $reason) {
    $failure = MailFailure::from($exception, new MailServer('smtp.example.com', 25, 'coresmith', 'secret', 'coresmith@example.com'));

    expect($failure->reason)->toBe($reason)
        ->and($failure->field)->toBe($field);
})->with([
    'no answer' => [new TransportException('Connection could not be established with host "smtp.example.com:25": stream_socket_client(): Unable to connect to smtp.example.com:25 (Operation timed out)'), 'port', "smtp.example.com didn't answer on port 25. Most providers use 587 or 465, and some hosting companies block both until you ask."],
    'an answer that stops' => [new TransportException('Connection to "smtp.example.com:25" timed out.'), 'port', "smtp.example.com didn't answer on port 25. Most providers use 587 or 465, and some hosting companies block both until you ask."],
    'no encryption' => [new TransportException('TLS required but neither TLS or STARTTLS are in use.'), 'port', "smtp.example.com doesn't encrypt connections on port 25, so Coresmith didn't send your password. Try port 587 or 465."],
    'a certificate for another name' => [new TransportException("Unable to connect with STARTTLS: stream_socket_enable_crypto(): Peer certificate CN=`mail.example.net' did not match expected CN=`smtp.example.com'"), 'host', "Coresmith can't trust the certificate smtp.example.com uses, so it didn't connect. Use the exact name your email provider gives."],
    'plain text on an encrypted port' => [new TransportException('Connection could not be established with host "ssl://smtp.example.com:25": stream_socket_client(): SSL operation failed with code 1. OpenSSL Error messages: error:0A00010B:SSL routines::wrong version number'), 'port', "Coresmith couldn't make an encrypted connection to smtp.example.com on port 25. Try port 587 or 465."],
    'no password sign-in' => [new TransportException('Failed to find an authenticator supported by the SMTP server, which currently supports: "xoauth2".'), 'username', "smtp.example.com doesn't accept a username and password. Ask your email provider how to send over SMTP."],
    'a long answer over several lines' => [new UnexpectedResponseException("Expected response code \"250\" but got code \"554\", with message \"554-5.7.1 Blocked.\r\n554 5.7.1 See https://example.com/why\".", 554), 'from', 'smtp.example.com refused the email. It said: 554-5.7.1 Blocked. 554 5.7.1 See https://example.com/why'],
    'no answer at all' => [new UnexpectedResponseException('Expected response code "250" but got empty code.'), 'from', 'smtp.example.com closed the connection without an answer. Try again in a few minutes.'],
    'anything else' => [new TransportException('Something new.'), 'host', "Coresmith couldn't send through smtp.example.com. Something new."],
]);

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\Edition;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\TestEmailNotification;
use App\Services\Mail\MailFailure;
use App\Services\Mail\MailManager;
use App\Services\Mail\MailServer;
use App\Services\Mail\SavedMailServer;
use App\Support\Mailer;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\ExceptionInterface;

final class EmailSettingsController extends Controller
{
    public function update(Request $request, MailManager $mail): RedirectResponse
    {
        $this->authorizeEmail($request);

        $server = $this->server($request);

        try {
            $mail->trying($server, fn() => $this->sendTest($request->user(), $server));
        } catch (ExceptionInterface $exception) {
            $failure = MailFailure::from($exception, $server);

            throw ValidationException::withMessages([$failure->field => $failure->reason]);
        }

        $event = SavedMailServer::get() === null ? 'email_set_up' : 'email_changed';

        SavedMailServer::save($server);

        activity()->causedBy($request->user())->withProperties(['server' => $server->address(), 'from' => $server->from])->log($event);

        return back()->with('success', "Saved. A test email is on its way to {$request->user()->email}.");
    }

    public function test(Request $request): RedirectResponse
    {
        $this->authorizeEmail($request);

        if (!Mailer::delivers()) {
            return back()->with('error', 'Set up email first.');
        }

        $server = SavedMailServer::get() ?? MailServer::fromFile();

        try {
            $this->sendTest($request->user(), $server);
        } catch (ExceptionInterface $exception) {
            return back()->with('error', $server === null ? "The test didn't go through. {$exception->getMessage()}" : MailFailure::from($exception, $server)->reason);
        }

        return back()->with('success', "A test email is on its way to {$request->user()->email}.");
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->authorizeEmail($request);

        SavedMailServer::forget();

        activity()->causedBy($request->user())->log('email_turned_off');

        return back()->with('success', Mailer::delivers() ? 'Done. Coresmith uses the email settings in its .env file again.' : 'Coresmith no longer sends email.');
    }

    private function sendTest(User $user, ?MailServer $server): void
    {
        $user->notifyNow(new TestEmailNotification($server?->address(), $server?->from ?? (string) config('mail.from.address')));
    }

    private function server(Request $request): MailServer
    {
        $saved = SavedMailServer::get();
        $request->merge(['host' => strtolower(trim((string) $request->input('host')))]);
        $same = $saved?->username !== null && $saved->host === $request->input('host') && $saved->username === $request->input('username');

        $validated = $request->validate([
            'host' => ['required', 'string', 'max:253', function (string $attribute, mixed $value, Closure $fail): void {
                if (filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false && filter_var($value, FILTER_VALIDATE_IP) === false) {
                    $fail("That doesn't look like a mail server. Try smtp.example.com.");
                }
            }],
            'port' => ['required', 'integer', 'between:1,65535'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => [...($same ? [] : ['required_with:username']), 'nullable', 'string', 'max:1000'],
            'from' => ['required', 'email', 'max:255'],
        ], [
            'host.required' => "Enter your provider's mail server, like smtp.example.com.",
            'port' => 'Enter a port between 1 and 65535. Most providers use 587.',
            'password.required_with' => $saved?->username === null ? 'Enter the password for this username.' : 'Enter the password again, since the server or username changed.',
            'from' => 'Enter the address Coresmith sends from, like coresmith@example.com.',
        ]);

        $username = $validated['username'] ?? null;

        return new MailServer(
            $validated['host'],
            (int) $validated['port'],
            $username,
            $username === null ? null : ($validated['password'] ?? $saved?->password),
            $validated['from'],
        );
    }

    private function authorizeEmail(Request $request): void
    {
        abort_if(Edition::current()->isCloud(), 404);
        abort_unless($request->user()->managesInstance(), 403);
    }
}

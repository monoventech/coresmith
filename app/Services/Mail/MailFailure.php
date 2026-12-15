<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Mail;

use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

final readonly class MailFailure
{
    private function __construct(public string $field, public string $reason) {}

    public static function from(Throwable $exception, MailServer $server): self
    {
        $said = $exception->getMessage();
        $host = $server->host;
        $port = $server->port;

        return match (true) {
            $exception->getCode() === 530 && $server->username === null => new self('username', "{$host} needs a username and password."),
            $exception instanceof UnexpectedResponseException => new self('from', self::answer($said) === ''
                ? "{$host} closed the connection without an answer. Try again in a few minutes."
                : "{$host} refused the email. It said: " . self::answer($said)),
            Str::contains($said, ['SMTPUTF8', 'non-ASCII']) => new self('from', "{$host} can't send to or from an address with accented letters. Use one without them."),
            Str::contains($said, ['getaddrinfo', 'Name or service not known', 'nodename nor servname']) => new self('host', "Coresmith can't find {$host}. Check the spelling."),
            Str::contains($said, 'TLS required') => new self('port', "{$host} doesn't encrypt connections on port {$port}, so Coresmith didn't send your password. Try port 587 or 465."),
            Str::contains($said, ['certificate verify failed', 'did not match expected']) => new self('host', "Coresmith can't trust the certificate {$host} uses, so it didn't connect. Use the exact name your email provider gives."),
            Str::contains($said, ['SSL', 'STARTTLS', 'crypto']) => new self('port', "Coresmith couldn't make an encrypted connection to {$host} on port {$port}. Try port 587 or 465."),
            Str::contains($said, 'Failed to authenticate') => new self('password', "{$host} refused this username and password. Some providers want an app password or an API key here."),
            Str::contains($said, 'Failed to find an authenticator') => new self('username', "{$host} doesn't accept a username and password. Ask your email provider how to send over SMTP."),
            Str::contains($said, 'Connection refused') => new self('port', "{$host} isn't taking connections on port {$port}. Most providers use 587 or 465."),
            Str::contains($said, ['timed out', 'unreachable', 'No route to host']) => new self('port', "{$host} didn't answer on port {$port}. Most providers use 587 or 465, and some hosting companies block both until you ask."),
            default => new self('host', Str::limit(Str::squish("Coresmith couldn't send through {$host}. {$said}"), 300)),
        };
    }

    private static function answer(string $said): string
    {
        preg_match('/with message "(.*)"\.$/s', $said, $found);

        return Str::limit(Str::squish($found[1] ?? ''), 200);
    }
}

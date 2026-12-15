<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Mail;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\ExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

final readonly class WatchedTransport implements TransportInterface
{
    public function __construct(private TransportInterface $transport, private MailServer $server) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            $sent = $this->transport->send($message, $envelope);
        } catch (ExceptionInterface $exception) {
            SavedMailServer::failed(MailFailure::from($exception, $this->server)->reason);

            throw $exception;
        }

        SavedMailServer::worked();

        return $sent;
    }

    public function __toString(): string
    {
        return (string) $this->transport;
    }
}

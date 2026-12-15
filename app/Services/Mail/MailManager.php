<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Mail;

use Closure;
use Illuminate\Mail\MailManager as LaravelMailManager;

final class MailManager extends LaravelMailManager
{
    public const SAVED = 'saved';

    private ?MailServer $server = null;

    private ?MailServer $trial = null;

    public function mailer($name = null)
    {
        $server = $this->trial ?? SavedMailServer::get();

        if ($server?->config() !== $this->server?->config()) {
            $this->purge(self::SAVED);
            $this->server = $server;
        }

        return parent::mailer($name);
    }

    public function trying(MailServer $server, Closure $send): void
    {
        $this->trial = $server;

        try {
            $send();
        } finally {
            $this->trial = null;
            $this->server = null;
            $this->purge(self::SAVED);
        }
    }

    public function getDefaultDriver()
    {
        return $this->server === null ? parent::getDefaultDriver() : self::SAVED;
    }

    public function createSymfonyTransport(array $config)
    {
        $transport = parent::createSymfonyTransport($config);

        return $this->trial !== null || $this->server === null || ($config['name'] ?? null) !== self::SAVED
            ? $transport
            : new WatchedTransport($transport, $this->server);
    }

    protected function getConfig(string $name)
    {
        return $name === self::SAVED ? $this->server?->config() : parent::getConfig($name);
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Mail;

use App\Support\Mailer;
use SensitiveParameter;

final readonly class MailServer
{
    public const SECONDS = 10;

    public function __construct(
        public string $host,
        public int $port,
        public ?string $username,
        #[SensitiveParameter] public ?string $password,
        public string $from,
    ) {}

    public static function fromFile(): ?self
    {
        $config = Mailer::name() === 'smtp' ? config('mail.mailers.smtp') : null;

        return blank($config['host'] ?? null) ? null : new self(
            (string) $config['host'],
            (int) ($config['port'] ?? 0),
            $config['username'] ?? null,
            $config['password'] ?? null,
            (string) config('mail.from.address'),
        );
    }

    public function address(): string
    {
        return "{$this->host}:{$this->port}";
    }

    /**
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return [
            'transport' => 'smtp',
            'host' => filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? $this->host : "[{$this->host}]",
            'port' => $this->port,
            'username' => $this->username,
            'password' => $this->password,
            'timeout' => self::SECONDS,
            'ping_threshold' => 0,
            'local_domain' => config('mail.mailers.smtp.local_domain'),
            'require_tls' => $this->username !== null && !$this->onThisMachine(),
            'from' => ['address' => $this->from, 'name' => config('mail.from.name')],
        ];
    }

    private function onThisMachine(): bool
    {
        return in_array($this->host, ['localhost', '::1'], true) || preg_match('/^127(\.\d{1,3}){3}$/', $this->host) === 1;
    }
}

<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\Edition;
use App\Models\User;
use App\Services\Mail\MailServer;
use App\Services\Mail\SavedMailServer;
use App\Support\Mailer;
use Carbon\CarbonImmutable;

final class EmailPresenter
{
    public const SAVED = 'saved';

    public const FILE = 'file';

    public const OFF = 'off';

    /**
     * @return array{state: string, host: ?string, port: ?int, username: ?string, from: ?string, failure: array{reason: string, when: ?string}|null, in_file: bool}|null
     */
    public function present(User $user): ?array
    {
        if (Edition::current()->isCloud()) {
            return null;
        }

        $saved = SavedMailServer::get();
        $inFile = Mailer::deliversFromFile();
        $server = $saved ?? ($inFile ? MailServer::fromFile() : null);
        $failure = $saved === null ? null : SavedMailServer::failure();

        return [
            'state' => match (true) {
                $saved !== null => self::SAVED,
                $inFile => self::FILE,
                default => self::OFF,
            },
            'host' => $server?->host,
            'port' => $server?->port,
            'username' => $user->managesInstance() ? $server?->username : null,
            'from' => $server?->from ?? ($inFile ? (string) config('mail.from.address') : null),
            'failure' => $failure === null ? null : ['reason' => $failure['reason'], 'when' => self::when($failure['at'])],
            'in_file' => $inFile,
        ];
    }

    /**
     * @return array{can_set_up: bool}|null
     */
    public function missing(User $user): ?array
    {
        return Edition::current()->isCloud() || Mailer::delivers() ? null : ['can_set_up' => $user->managesInstance()];
    }

    private static function when(string $at): ?string
    {
        $when = Formats::when(CarbonImmutable::parse($at));

        return $when === 'now' ? null : $when;
    }
}

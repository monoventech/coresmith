<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\CheckIns;

use App\Http\Controllers\Settings\CheckInController;
use App\Models\CheckIn;
use App\Models\Team;
use App\Models\User;
use App\Services\Panel\Formats;
use App\Services\Panel\Paging;
use App\Services\Teams\TeamAccess;
use App\Services\Teams\TeamUrls;

final class CheckInPresenter
{
    public const PER_PAGE = 10;

    public const ON_FLEET = 6;

    public const WAITS = [
        5 => '5 minutes',
        15 => '15 minutes',
        60 => 'an hour',
        1440 => 'a day',
        10080 => 'a week',
    ];

    public function __construct(private readonly TeamAccess $access, private readonly TeamUrls $urls) {}

    /**
     * @return array{key: string, label: string, tone: string}
     */
    public static function state(CheckIn $checkIn): array
    {
        [$key, $label, $tone] = match (true) {
            $checkIn->paused => ['paused', 'Paused', 'default'],
            $checkIn->quiet_since !== null => ['quiet', 'Gone quiet', 'destructive'],
            $checkIn->last_at === null => ['waiting', 'Waiting for the first call', 'default'],
            default => ['calling', 'Calling', 'success'],
        };

        return ['key' => $key, 'label' => $label, 'tone' => $tone];
    }

    /**
     * @return array<string, mixed>
     */
    public function settings(Team $team, User $user, ?int $page, ?string $opened = null): array
    {
        $ids = $this->access->checkIns($user, $team)->orderBy('name')->orderBy('id')->pluck('id');
        $at = $opened === null ? false : $ids->search($opened, strict: true);
        $page = $at === false ? min(max(1, (int) $page), max(1, (int) ceil($ids->count() / self::PER_PAGE))) : intdiv($at, self::PER_PAGE) + 1;
        $checkIns = $this->access->checkIns($user, $team)->with(['creator', 'team'])->orderBy('name')->orderBy('id')->paginate(self::PER_PAGE, pageName: 'check_ins_page', page: $page)->withQueryString()->fragment('check-ins');

        return [
            'rows' => $checkIns->getCollection()->map(fn(CheckIn $checkIn): array => [
                ...$this->row($checkIn),
                'quiet_after_minutes' => $checkIn->quiet_after_minutes,
                'only_creator' => $checkIn->only_creator,
                'creator' => $checkIn->created_by === $user->getKey() ? null : $checkIn->creator?->name,
                'link' => $user->can('update', $checkIn) ? $this->urls->canonical('/api/check-in/' . $checkIn->token) : null,
            ])->values()->all(),
            'pages' => Paging::present($checkIns),
            'waits' => array_map(fn(int $minutes, string $label): array => ['value' => (string) $minutes, 'label' => $label], array_keys(self::WAITS), self::WAITS),
            'can_add' => $user->can('create', [CheckIn::class, $team]),
            'most' => CheckInController::MOST,
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, more: int}
     */
    public function fleet(Team $team, User $user): array
    {
        $checkIns = $this->access->checkIns($user, $team)->orderByRaw('case when quiet_since is null then 1 else 0 end')->orderBy('name')->get();

        return ['rows' => $checkIns->take(self::ON_FLEET)->map($this->row(...))->values()->all(), 'more' => max(0, $checkIns->count() - self::ON_FLEET)];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(CheckIn $checkIn): array
    {
        return [
            'id' => $checkIn->getKey(),
            'name' => $checkIn->name,
            'state' => self::state($checkIn),
            'last' => Formats::when($checkIn->last_at),
            'waits' => self::WAITS[$checkIn->quiet_after_minutes] ?? "{$checkIn->quiet_after_minutes} minutes",
        ];
    }
}

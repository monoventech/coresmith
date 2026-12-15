<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Edition;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\PasswordLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class TeamMemberPasswordLinkController extends Controller
{
    public function __invoke(Request $request, Team $team, User $user, PasswordLinks $links): RedirectResponse
    {
        abort_if(Edition::current()->isCloud(), 404);
        $this->authorize('createPasswordLinks', $team);
        abort_unless($user->belongsToTeam($team), 404);
        abort_if($user->is($request->user()), 403);

        if (!PasswordLinks::offers()) {
            return back()->with('error', 'Coresmith can send email now. Ask them to choose "Forgot it?" on the sign-in page.');
        }

        if (!PasswordLinks::ownsEveryTeamOf($request->user(), $user)) {
            return back()->with('error', "{$user->name} is also in a team you don't own, so create their link on Coresmith's server.");
        }

        activity()->performedOn($team)->causedBy($request->user())->withProperties(['email' => $user->email])->log(PasswordLinks::CREATED);

        return back()->with('passwordLink', $links->create($user));
    }
}

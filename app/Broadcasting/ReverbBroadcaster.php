<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;

final class ReverbBroadcaster extends PusherBroadcaster
{
    public function validAuthenticationResponse($request, $result)
    {
        $channel = (string) $request->channel_name;

        if (!str_starts_with($channel, 'private')) {
            return parent::validAuthenticationResponse($request, $result);
        }

        $user = $this->retrieveUser($request, $this->normalizeChannelName($channel));
        $data = (string) json_encode(['user_id' => (string) $user->getAuthIdentifier()]);

        return $this->decodePusherResponse($request, $this->pusher->authorizeChannel($channel, (string) $request->socket_id, $data));
    }
}

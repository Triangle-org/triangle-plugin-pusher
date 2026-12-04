<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
    'process' => [
        'pusher' => [
            'handler' => Triangle\Pusher::class,
            'listen' => config('plugin.triangle.pusher.app.listen'),
            'protocol' => Triangle\Pusher\Protocol::class,
            'count' => 1,
            'reloadable' => false,
            'constructor' => [
                config('plugin.triangle.pusher.app.app_id'),
                config('plugin.triangle.pusher.app.app_key'),
                config('plugin.triangle.pusher.app.app_secret'),
                config('plugin.triangle.pusher.app.max_message_bytes'),
                config('plugin.triangle.pusher.app.max_connections'),
                config('plugin.triangle.pusher.app.allow_client_events'),
                config('plugin.triangle.pusher.app.max_presence_user_info_bytes', 1_024),
                config('plugin.triangle.pusher.app.max_presence_subscriptions', 10_000),
                config('plugin.triangle.pusher.app.max_presence_subscriptions_per_channel', 500),
                config('plugin.triangle.pusher.app.max_presence_state_bytes', 16_777_216),
            ],
        ],
    ],
];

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
            ],
        ],
    ],
];

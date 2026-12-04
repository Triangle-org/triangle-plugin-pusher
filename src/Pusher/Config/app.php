<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
    'enable' => false,
    'listen' => getenv('PUSHER_LISTEN') ?: 'tcp://127.0.0.1:3131',
    'app_id' => getenv('PUSHER_APP_ID') ?: '',
    'app_key' => getenv('PUSHER_APP_KEY') ?: '',
    'app_secret' => getenv('PUSHER_APP_SECRET') ?: '',
    'max_message_bytes' => 10_000,
    'max_connections' => 1_000,
    'allow_client_events' => false,
    'max_presence_user_info_bytes' => 1_024,
    'max_presence_subscriptions' => 10_000,
    'max_presence_subscriptions_per_channel' => 500,
    'max_presence_state_bytes' => 16_777_216,
];

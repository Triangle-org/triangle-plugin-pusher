<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use localzet\Server;
use Triangle\Pusher;
use Triangle\Pusher\Protocol;

$port = (int)(getenv('PUSHER_TEST_PORT') ?: 0);
if ($port < 1) {
    throw new RuntimeException('PUSHER_TEST_PORT must be set.');
}

localzet_start(
    name: 'pusher-integration-test',
    count: 1,
    listen: 'tcp://127.0.0.1:' . $port,
    protocol: Protocol::class,
    handler: Pusher::class,
    constructor: ['42', 'test-key', 'test-secret-that-is-long-enough', 10_000, 25, true],
);

Server::runAll();

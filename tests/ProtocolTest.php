<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Triangle\Pusher\Tests;

use PHPUnit\Framework\TestCase;
use Triangle\Pusher\Protocol;

final class ProtocolTest extends TestCase
{
    public function testWebSocketUpgradeIsDetectedFromHeaderBlock(): void
    {
        self::assertTrue(Protocol::isWebSocketUpgrade("GET /app/key HTTP/1.1\r\nUpgrade: websocket\r\nConnection: Upgrade"));
        self::assertFalse(Protocol::isWebSocketUpgrade("GET /apps/42/events HTTP/1.1\r\nContent-Type: application/json"));
    }
}

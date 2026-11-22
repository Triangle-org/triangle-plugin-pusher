<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Triangle\Pusher;

use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\Http;
use localzet\Server\Protocols\ProtocolInterface;
use localzet\Server\Protocols\Websocket;

/** Routes HTTP API requests and WebSocket frames through one worker. */
final class Protocol implements ProtocolInterface
{
    public static function input(string $buffer, ConnectionInterface $connection): int
    {
        if (!$connection instanceof TcpConnection) {
            throw new \InvalidArgumentException('Pusher protocol requires TcpConnection.');
        }

        if (($connection->context->pusherWebSocket ?? false) === true) {
            return Websocket::input($buffer, $connection);
        }

        if (($connection->context->pusherHttp ?? false) === true) {
            return Http::input($buffer, $connection);
        }

        $headerEnd = strpos($buffer, "\r\n\r\n");
        if ($headerEnd === false) {
            return Http::input($buffer, $connection);
        }

        $head = substr($buffer, 0, $headerEnd);
        if (self::isWebSocketUpgrade($head)) {
            $connection->context->pusherWebSocket = true;
            return Websocket::input($buffer, $connection);
        }

        $connection->context->pusherHttp = true;
        return Http::input($buffer, $connection);
    }

    public static function decode(string $buffer, ConnectionInterface $connection): mixed
    {
        if (!$connection instanceof TcpConnection) {
            throw new \InvalidArgumentException('Pusher protocol requires TcpConnection.');
        }

        if (($connection->context->pusherWebSocket ?? false) === true) {
            if ($buffer !== '' && (ord($buffer[0]) & 0x0f) === 0x2) {
                $connection->close(Websocket::frame(pack('n', 1003) . 'Text frames required.', 0x8), true);
                return null;
            }
            return Websocket::decode($buffer, $connection);
        }

        return Http::decode($buffer, $connection);
    }

    public static function encode(mixed $data, ConnectionInterface $connection): string
    {
        if (!$connection instanceof TcpConnection) {
            throw new \InvalidArgumentException('Pusher protocol requires TcpConnection.');
        }

        if (($connection->context->websocketHandshake ?? false) === true) {
            return Websocket::encode($data, $connection);
        }

        return Http::encode($data, $connection);
    }

    public static function isWebSocketUpgrade(string $head): bool
    {
        return (bool)preg_match('/(?:^|\r\n)upgrade\s*:\s*websocket\s*(?:\r\n|$)/i', $head);
    }
}

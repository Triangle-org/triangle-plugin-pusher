<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Triangle\Pusher\Tests;

use PHPUnit\Framework\TestCase;
use Triangle\Pusher\Signature;

final class PusherIntegrationTest extends TestCase
{
    private const KEY = 'test-key';
    private const SECRET = 'test-secret-that-is-long-enough';

    /** @var resource|null */
    private $process;
    private int $port;
    private string $logPath;

    protected function setUp(): void
    {
        if (!function_exists('proc_open') || !function_exists('pcntl_fork')) {
            self::markTestSkipped('Integration test requires proc_open and pcntl.');
        }

        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    private function startServer(array $presenceLimits = []): void
    {
        $this->stopServer();
        $this->port = $this->findFreePort();
        $this->logPath = sys_get_temp_dir() . '/pusher-test-' . bin2hex(random_bytes(6)) . '.log';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $this->logPath, 'a'],
            2 => ['file', $this->logPath, 'a'],
        ];
        $environment = array_merge($_ENV, [
            'PUSHER_TEST_PORT' => (string)$this->port,
        ], $presenceLimits);
        $this->process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/pusher-server.php', 'start'],
            $descriptors,
            $pipes,
            dirname(__DIR__),
            $environment,
        );
        if (!is_resource($this->process)) {
            self::fail('Could not start the integration server.');
        }
        fclose($pipes[0]);

        $deadline = microtime(true) + 8;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errorCode, $errorMessage, 0.15);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            usleep(50_000);
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                self::fail('Integration server exited early: ' . $this->readLog());
            }
        }

        self::fail('Integration server did not become ready: ' . $this->readLog());
    }

    private function stopServer(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        unset($this->process);
        if (isset($this->logPath)) {
            @unlink($this->logPath);
        }
        unset($this->logPath);
    }

    public function testSignedHttpEventsAndPrivateClientEventsReachSubscribers(): void
    {
        $first = $this->connectWebSocket();
        $second = $this->connectWebSocket();
        try {
            $firstEstablished = $this->readEvent($first);
            $secondEstablished = $this->readEvent($second);
            $firstSocketId = json_decode($firstEstablished['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $secondSocketId = json_decode($secondEstablished['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];

            $this->writeClientFrame($first, json_encode(['event' => 'pusher:ping', 'data' => new \stdClass()], JSON_THROW_ON_ERROR));
            $pong = $this->readEvent($first);
            self::assertSame('pusher:pong', $pong['event']);
            self::assertSame([], $pong['data']);

            foreach ([[$first, $firstSocketId], [$second, $secondSocketId]] as [$socket, $socketId]) {
                $auth = Signature::channelAuthorization(self::KEY, self::SECRET, $socketId, 'private-room');
                $this->writeClientFrame($socket, json_encode([
                    'event' => 'pusher:subscribe',
                    'data' => ['channel' => 'private-room', 'auth' => $auth],
                ], JSON_THROW_ON_ERROR));
                self::assertSame('pusher_internal:subscription_succeeded', $this->readEvent($socket)['event']);
            }

            $body = json_encode([
                'name' => 'server-update',
                'channels' => ['private-room'],
                'data' => '{"source":"http"}',
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $response = $this->postSignedEvent($body);
            self::assertStringContainsString('200 OK', $response);
            $httpEvent = $this->readEvent($second);
            self::assertSame('server-update', $httpEvent['event']);
            self::assertSame('{"source":"http"}', $httpEvent['data']);

            $plainTextBody = json_encode([
                'name' => 'plain-text-update',
                'channel' => 'private-room',
                'data' => 'hello',
            ], JSON_THROW_ON_ERROR);
            self::assertStringContainsString('200 OK', $this->postSignedEvent($plainTextBody));
            self::assertSame('hello', $this->readEvent($second)['data']);

            $clientData = ['event' => 'client-message', 'channel' => 'private-room', 'data' => ['text' => 'hello']];
            $this->writeClientFrame($first, json_encode($clientData, JSON_THROW_ON_ERROR));
            $clientEvent = $this->readEvent($second);
            self::assertSame('client-message', $clientEvent['event']);
            self::assertSame('private-room', $clientEvent['channel']);
            self::assertSame('{"text":"hello"}', $clientEvent['data']);

            $this->writeClientFrame($first, json_encode([
                'event' => 'client-text',
                'channel' => 'private-room',
                'data' => 'plain text',
            ], JSON_THROW_ON_ERROR));
            self::assertSame('plain text', $this->readEvent($second)['data']);
        } finally {
            fclose($first);
            fclose($second);
        }
    }

    public function testForgedRestSignatureAndOversizedPayloadAreRejected(): void
    {
        $forged = $this->postSignedEvent(
            '{"name":"safe-event","channel":"public-room","data":"x"}',
            forged: true,
        );
        self::assertStringContainsString('401 Unauthorized', $forged);

        $oversizedBody = json_encode([
            'name' => 'large-event',
            'channel' => 'public-room',
            'data' => str_repeat('x', 10_001),
        ], JSON_THROW_ON_ERROR);
        $oversized = $this->postSignedEvent($oversizedBody);
        self::assertStringContainsString('413 Payload Too Large', $oversized);

        self::assertStringContainsString('400 Bad Request', $this->postSignedEvent('{'));
    }

    public function testMalformedWebSocketEndpointIsRejectedAndConnectionCanCloseCleanly(): void
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . $this->port, $code, $message, 2);
        self::assertIsResource($socket);
        stream_set_timeout($socket, 2);
        fwrite($socket, "GET /app/wrong?protocol=7 HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $response = stream_get_contents($socket);
        self::assertStringContainsString('400 Bad Request', (string)$response);
        fclose($socket);
    }

    public function testBinaryWebSocketFramesAreRejected(): void
    {
        $socket = $this->connectWebSocket();
        try {
            $this->readEvent($socket);
            $this->writeClientFrame($socket, 'binary payload', 2);
            $header = $this->readExact($socket, 2);
            self::assertSame(0x8, ord($header[0]) & 0x0f);
            $length = ord($header[1]) & 0x7f;
            self::assertSame(1003, unpack('n', $this->readExact($socket, $length))[1]);
        } finally {
            fclose($socket);
        }
    }

    public function testPresenceMembershipAndUnsubscribeLifecycle(): void
    {
        $first = $this->connectWebSocket();
        $second = $this->connectWebSocket();
        try {
            $firstSocketId = json_decode($this->readEvent($first)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $secondSocketId = json_decode($this->readEvent($second)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $firstChannelData = '{"user_id":"u-1","user_info":{}}';
            $secondChannelData = '{"user_id":"u-2","user_info":{"name":"Grace"}}';

            $this->subscribePresence($first, $firstSocketId, $firstChannelData);
            self::assertSame('pusher_internal:subscription_succeeded', $this->readEvent($first)['event']);
            $this->subscribePresence($second, $secondSocketId, $secondChannelData);
            $snapshot = $this->readEvent($second);
            self::assertSame('pusher_internal:subscription_succeeded', $snapshot['event']);
            $presence = json_decode($snapshot['data'], false, 16, JSON_THROW_ON_ERROR)->presence;
            self::assertSame(2, $presence->count);
            self::assertSame(['u-1', 'u-2'], $presence->ids);
            self::assertInstanceOf(\stdClass::class, $presence->hash->{'u-1'});

            $added = $this->readEvent($first);
            self::assertSame('pusher_internal:member_added', $added['event']);
            self::assertSame('u-2', json_decode($added['data'], true, 16, JSON_THROW_ON_ERROR)['user_id']);

            $this->writeClientFrame($second, json_encode([
                'event' => 'pusher:unsubscribe',
                'data' => ['channel' => 'presence-room'],
            ], JSON_THROW_ON_ERROR));
            $removed = $this->readEvent($first);
            self::assertSame('pusher_internal:member_removed', $removed['event']);
            self::assertSame('u-2', json_decode($removed['data'], true, 16, JSON_THROW_ON_ERROR)['user_id']);
        } finally {
            fclose($first);
            fclose($second);
        }
    }

    public function testPresenceUserInfoLimitRejectsOversizeWithoutReservingSubscription(): void
    {
        $maxBytes = 40;
        $this->startServer([
            'PUSHER_TEST_MAX_PRESENCE_USER_INFO_BYTES' => (string)$maxBytes,
            'PUSHER_TEST_MAX_PRESENCE_SUBSCRIPTIONS' => '10',
            'PUSHER_TEST_MAX_PRESENCE_CHANNEL_SUBSCRIPTIONS' => '10',
            'PUSHER_TEST_MAX_PRESENCE_STATE_BYTES' => '10000',
        ]);

        $socket = $this->connectWebSocket();
        try {
            $socketId = json_decode($this->readEvent($socket)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $boundaryUserInfo = ['label' => str_repeat('x', 28)];
            self::assertSame($maxBytes, strlen(json_encode((object)$boundaryUserInfo, JSON_THROW_ON_ERROR)));
            $boundary = json_encode([
                'user_id' => 'u-1',
                'user_info' => $boundaryUserInfo,
            ], JSON_THROW_ON_ERROR);
            $this->subscribePresence($socket, $socketId, $boundary);
            self::assertSame('pusher_internal:subscription_succeeded', $this->readEvent($socket)['event']);

            $oversizeUserInfo = ['label' => str_repeat('x', 29)];
            self::assertSame($maxBytes + 1, strlen(json_encode((object)$oversizeUserInfo, JSON_THROW_ON_ERROR)));
            $oversize = json_encode([
                'user_id' => 'u-2',
                'user_info' => $oversizeUserInfo,
            ], JSON_THROW_ON_ERROR);
            $this->subscribePresence($socket, $socketId, $oversize, 'presence-overflow');
            self::assertSame('pusher:error', $this->readEvent($socket)['event']);

            $validRetry = json_encode([
                'user_id' => 'u-3',
                'user_info' => ['label' => 'ok'],
            ], JSON_THROW_ON_ERROR);
            $this->subscribePresence($socket, $socketId, $validRetry, 'presence-overflow');
            $retry = $this->readEvent($socket);
            self::assertSame('pusher_internal:subscription_succeeded', $retry['event']);
            $presence = json_decode($retry['data'], false, 16, JSON_THROW_ON_ERROR)->presence;
            self::assertSame(1, $presence->count);
            self::assertSame(['u-3'], $presence->ids);
        } finally {
            fclose($socket);
        }
    }

    public function testGlobalPresenceSubscriptionLimitIsReleasedWhenConnectionCloses(): void
    {
        $this->startServer([
            'PUSHER_TEST_MAX_PRESENCE_USER_INFO_BYTES' => '128',
            'PUSHER_TEST_MAX_PRESENCE_SUBSCRIPTIONS' => '1',
            'PUSHER_TEST_MAX_PRESENCE_CHANNEL_SUBSCRIPTIONS' => '10',
            'PUSHER_TEST_MAX_PRESENCE_STATE_BYTES' => '10000',
        ]);

        $first = $this->connectWebSocket();
        $second = $this->connectWebSocket();
        try {
            $firstSocketId = json_decode($this->readEvent($first)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $secondSocketId = json_decode($this->readEvent($second)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $firstData = '{"user_id":"u-1","user_info":{}}';
            $secondData = '{"user_id":"u-1","user_info":{}}';

            $this->subscribePresence($first, $firstSocketId, $firstData, 'presence-global-first');
            self::assertSame('pusher_internal:subscription_succeeded', $this->readEvent($first)['event']);
            $this->subscribePresence($second, $secondSocketId, $secondData, 'presence-global-second');
            self::assertSame('pusher:error', $this->readEvent($second)['event']);

            fclose($first);
            $deadline = microtime(true) + 4;
            $retry = null;
            do {
                $this->subscribePresence($second, $secondSocketId, $secondData, 'presence-global-second');
                $retry = $this->readEvent($second);
                if ($retry['event'] === 'pusher_internal:subscription_succeeded') {
                    break;
                }
                self::assertSame('pusher:error', $retry['event']);
                usleep(50_000);
            } while (microtime(true) < $deadline);

            self::assertSame('pusher_internal:subscription_succeeded', $retry['event']);
            $presence = json_decode($retry['data'], false, 16, JSON_THROW_ON_ERROR)->presence;
            self::assertSame(1, $presence->count);
            self::assertSame(['u-1'], $presence->ids);
        } finally {
            if (is_resource($first)) {
                fclose($first);
            }
            fclose($second);
        }
    }

    public function testPerChannelPresenceSubscriptionLimitIsReleasedOnUnsubscribe(): void
    {
        $this->startServer([
            'PUSHER_TEST_MAX_PRESENCE_USER_INFO_BYTES' => '128',
            'PUSHER_TEST_MAX_PRESENCE_SUBSCRIPTIONS' => '10',
            'PUSHER_TEST_MAX_PRESENCE_CHANNEL_SUBSCRIPTIONS' => '1',
            'PUSHER_TEST_MAX_PRESENCE_STATE_BYTES' => '10000',
        ]);

        $first = $this->connectWebSocket();
        $second = $this->connectWebSocket();
        try {
            $firstSocketId = json_decode($this->readEvent($first)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $secondSocketId = json_decode($this->readEvent($second)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $firstData = '{"user_id":"u-1","user_info":{}}';
            $secondData = '{"user_id":"u-1","user_info":{}}';

            $this->subscribePresence($first, $firstSocketId, $firstData);
            self::assertSame('pusher_internal:subscription_succeeded', $this->readEvent($first)['event']);
            $this->subscribePresence($second, $secondSocketId, $secondData);
            self::assertSame('pusher:error', $this->readEvent($second)['event']);

            $this->writeClientFrame($first, json_encode([
                'event' => 'pusher:unsubscribe',
                'data' => ['channel' => 'presence-room'],
            ], JSON_THROW_ON_ERROR));
            $this->subscribePresence($second, $secondSocketId, $secondData);
            $retry = $this->readEvent($second);
            self::assertSame('pusher_internal:subscription_succeeded', $retry['event']);
            $presence = json_decode($retry['data'], false, 16, JSON_THROW_ON_ERROR)->presence;
            self::assertSame(1, $presence->count);
            self::assertSame(['u-1'], $presence->ids);
        } finally {
            fclose($first);
            fclose($second);
        }
    }

    public function testPresenceStateByteLimitIsReleasedOnUnsubscribe(): void
    {
        $firstData = json_encode([
            'user_id' => 'u-1',
            'user_info' => ['label' => str_repeat('a', 40)],
        ], JSON_THROW_ON_ERROR);
        $secondData = json_encode([
            'user_id' => 'u-2',
            'user_info' => ['label' => str_repeat('b', 40)],
        ], JSON_THROW_ON_ERROR);
        $stateLimit = strlen($firstData) + strlen($secondData) - 1;
        $this->startServer([
            'PUSHER_TEST_MAX_PRESENCE_USER_INFO_BYTES' => '128',
            'PUSHER_TEST_MAX_PRESENCE_SUBSCRIPTIONS' => '10',
            'PUSHER_TEST_MAX_PRESENCE_CHANNEL_SUBSCRIPTIONS' => '10',
            'PUSHER_TEST_MAX_PRESENCE_STATE_BYTES' => (string)$stateLimit,
        ]);

        $first = $this->connectWebSocket();
        $second = $this->connectWebSocket();
        try {
            $firstSocketId = json_decode($this->readEvent($first)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $secondSocketId = json_decode($this->readEvent($second)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];

            $this->subscribePresence($first, $firstSocketId, $firstData, 'presence-state-first');
            self::assertSame('pusher_internal:subscription_succeeded', $this->readEvent($first)['event']);
            $this->subscribePresence($second, $secondSocketId, $secondData, 'presence-state-second');
            self::assertSame('pusher:error', $this->readEvent($second)['event']);

            $this->writeClientFrame($first, json_encode([
                'event' => 'pusher:unsubscribe',
                'data' => ['channel' => 'presence-state-first'],
            ], JSON_THROW_ON_ERROR));
            $this->subscribePresence($second, $secondSocketId, $secondData, 'presence-state-second');
            $retry = $this->readEvent($second);
            self::assertSame('pusher_internal:subscription_succeeded', $retry['event']);
            $presence = json_decode($retry['data'], false, 16, JSON_THROW_ON_ERROR)->presence;
            self::assertSame(1, $presence->count);
            self::assertSame(['u-2'], $presence->ids);
        } finally {
            fclose($first);
            fclose($second);
        }
    }

    public function testPresenceStateByteLimitIsReleasedWhenConnectionCloses(): void
    {
        $firstData = json_encode([
            'user_id' => 'u-1',
            'user_info' => ['label' => str_repeat('a', 40)],
        ], JSON_THROW_ON_ERROR);
        $secondData = json_encode([
            'user_id' => 'u-2',
            'user_info' => ['label' => str_repeat('b', 40)],
        ], JSON_THROW_ON_ERROR);
        $stateLimit = strlen($firstData) + strlen($secondData) - 1;
        $this->startServer([
            'PUSHER_TEST_MAX_PRESENCE_USER_INFO_BYTES' => '128',
            'PUSHER_TEST_MAX_PRESENCE_SUBSCRIPTIONS' => '10',
            'PUSHER_TEST_MAX_PRESENCE_CHANNEL_SUBSCRIPTIONS' => '10',
            'PUSHER_TEST_MAX_PRESENCE_STATE_BYTES' => (string)$stateLimit,
        ]);

        $first = $this->connectWebSocket();
        $second = $this->connectWebSocket();
        try {
            $firstSocketId = json_decode($this->readEvent($first)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];
            $secondSocketId = json_decode($this->readEvent($second)['data'], true, 16, JSON_THROW_ON_ERROR)['socket_id'];

            $this->subscribePresence($first, $firstSocketId, $firstData, 'presence-close-first');
            self::assertSame('pusher_internal:subscription_succeeded', $this->readEvent($first)['event']);
            $this->subscribePresence($second, $secondSocketId, $secondData, 'presence-close-second');
            self::assertSame('pusher:error', $this->readEvent($second)['event']);

            fclose($first);
            $deadline = microtime(true) + 4;
            $retry = null;
            do {
                $this->subscribePresence($second, $secondSocketId, $secondData, 'presence-close-second');
                $retry = $this->readEvent($second);
                if ($retry['event'] === 'pusher_internal:subscription_succeeded') {
                    break;
                }
                self::assertSame('pusher:error', $retry['event']);
                usleep(50_000);
            } while (microtime(true) < $deadline);

            self::assertSame('pusher_internal:subscription_succeeded', $retry['event']);
            $presence = json_decode($retry['data'], false, 16, JSON_THROW_ON_ERROR)->presence;
            self::assertSame(1, $presence->count);
            self::assertSame(['u-2'], $presence->ids);
        } finally {
            if (is_resource($first)) {
                fclose($first);
            }
            fclose($second);
        }
    }

    /** @return resource */
    private function connectWebSocket()
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . $this->port, $code, $message, 2);
        self::assertIsResource($socket, $message);
        stream_set_timeout($socket, 3);
        $key = base64_encode(random_bytes(16));
        fwrite($socket, "GET /app/" . self::KEY . "?protocol=7&client=test&version=1.0&flash=false HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $headers = '';
        while (!str_contains($headers, "\r\n\r\n")) {
            $byte = fread($socket, 1);
            if ($byte === '' || $byte === false) {
                self::fail('WebSocket handshake did not complete. ' . $this->readLog());
            }
            $headers .= $byte;
        }
        self::assertStringContainsString('101 Switching Protocols', $headers);
        return $socket;
    }

    /** @param resource $socket
     * @return array<string, mixed>
     */
    private function readEvent($socket): array
    {
        $deadline = microtime(true) + 3;
        do {
            $frame = $this->readFrame($socket);
            $event = json_decode($frame, true, 16, JSON_THROW_ON_ERROR);
            if (is_array($event) && isset($event['event'])) {
                return $event;
            }
        } while (microtime(true) < $deadline);

        self::fail('No Pusher protocol event arrived.');
    }

    /** @param resource $socket */
    private function writeClientFrame($socket, string $payload, int $opcode = 1): void
    {
        $mask = random_bytes(4);
        $length = strlen($payload);
        if ($length < 126) {
            $header = chr(0x80 | $opcode) . chr(0x80 | $length);
        } elseif ($length <= 0xffff) {
            $header = chr(0x80 | $opcode) . "\xfe" . pack('n', $length);
        } else {
            $header = chr(0x80 | $opcode) . "\xff" . pack('NN', 0, $length);
        }
        $masked = '';
        for ($i = 0; $i < $length; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        fwrite($socket, $header . $mask . $masked);
    }

    /** @param resource $socket */
    private function readFrame($socket): string
    {
        $header = $this->readExact($socket, 2);
        $first = ord($header[0]);
        $second = ord($header[1]);
        self::assertSame(1, $first & 0x0f, 'Expected a text frame.');
        $length = $second & 0x7f;
        if ($length === 126) {
            $length = unpack('n', $this->readExact($socket, 2))[1];
        } elseif ($length === 127) {
            $parts = unpack('Nhigh/Nlow', $this->readExact($socket, 8));
            $length = $parts['high'] * 4_294_967_296 + $parts['low'];
        }
        self::assertLessThanOrEqual(20_000, $length);
        return $this->readExact($socket, $length);
    }

    /** @param resource $socket */
    private function readExact($socket, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($socket, $length - strlen($buffer));
            if ($chunk === '' || $chunk === false) {
                self::fail('Unexpected end of socket data.');
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    private function postSignedEvent(string $body, bool $forged = false): string
    {
        $parameters = [
            'auth_key' => self::KEY,
            'auth_timestamp' => (string)time(),
            'auth_version' => '1.0',
            'body_md5' => md5($body),
        ];
        $signature = Signature::httpApi('POST', '/apps/42/events', $parameters, self::SECRET);
        $parameters['auth_signature'] = $forged ? str_repeat('0', 64) : $signature;
        ksort($parameters);
        $query = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $socket = stream_socket_client('tcp://127.0.0.1:' . $this->port, $code, $message, 2);
        self::assertIsResource($socket, $message);
        stream_set_timeout($socket, 3);
        fwrite($socket, "POST /apps/42/events?{$query} HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
        $response = stream_get_contents($socket);
        fclose($socket);
        return (string)$response;
    }

    /** @param resource $socket */
    private function subscribePresence($socket, string $socketId, string $channelData, string $channel = 'presence-room'): void
    {
        $authorization = Signature::channelAuthorization(
            self::KEY,
            self::SECRET,
            $socketId,
            $channel,
            $channelData,
        );
        $this->writeClientFrame($socket, json_encode([
            'event' => 'pusher:subscribe',
            'data' => [
                'channel' => $channel,
                'auth' => $authorization,
                'channel_data' => $channelData,
            ],
        ], JSON_THROW_ON_ERROR));
    }

    private function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertIsResource($socket, $message);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int)substr((string)$address, strrpos((string)$address, ':') + 1);
    }

    private function readLog(): string
    {
        return is_file($this->logPath) ? (string)file_get_contents($this->logPath) : '';
    }
}

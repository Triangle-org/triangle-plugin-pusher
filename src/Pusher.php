<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Triangle;

use InvalidArgumentException;
use JsonException;
use localzet\Server;
use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Connection\TcpConnection;
use localzet\Server\Protocols\Http\Request as HttpRequest;
use localzet\Server\Protocols\Http\Response as HttpResponse;
use localzet\Server\Protocols\Websocket;
use localzet\ServerAbstract;
use Triangle\Pusher\Signature;

final class Pusher extends ServerAbstract
{
    private const ACTIVITY_TIMEOUT = 120;
    private const SERVER_IDLE_TIMEOUT = 300;
    private const HTTP_CLOCK_SKEW = 600;
    private const MAX_HTTP_REQUEST_OVERHEAD = 20_000;
    private const MAX_CHANNELS_PER_EVENT = 100;
    private const MAX_SUBSCRIPTIONS_PER_CONNECTION = 100;
    private const MAX_CHANNEL_LENGTH = 164;
    private const MAX_EVENT_LENGTH = 200;

    /** @var array<string, array<int, TcpConnection>> */
    private array $channels = [];
    private int $presenceSubscriptionCount = 0;
    private int $presenceStateBytes = 0;

    public function __construct(
        private readonly string $appId,
        private readonly string $appKey,
        private readonly string $appSecret,
        private readonly int $maxMessageBytes = 10_000,
        private readonly int $maxConnections = 1_000,
        private readonly bool $allowClientEvents = false,
        private readonly int $maxPresenceUserInfoBytes = 1_024,
        private readonly int $maxPresenceSubscriptions = 10_000,
        private readonly int $maxPresenceSubscriptionsPerChannel = 500,
        private readonly int $maxPresenceStateBytes = 16_777_216,
    ) {
        if ($appId === '' || $appKey === '' || strlen($appSecret) < 16) {
            throw new InvalidArgumentException('Pusher app id, key and a secret of at least 16 bytes are required.');
        }
        if ($maxMessageBytes < 1 || $maxMessageBytes > 10_000) {
            throw new InvalidArgumentException('Pusher message limit must be between 1 and 10000 bytes.');
        }
        if ($maxConnections < 1) {
            throw new InvalidArgumentException('Pusher max connections must be positive.');
        }
        if ($maxPresenceUserInfoBytes < 1
            || $maxPresenceSubscriptions < 1
            || $maxPresenceSubscriptionsPerChannel < 1
            || $maxPresenceStateBytes < 1) {
            throw new InvalidArgumentException('Pusher presence limits must be positive.');
        }
    }

    public function onServerStart(Server &$server): void
    {
        if ($server->count !== 1) {
            throw new InvalidArgumentException('Pusher currently requires exactly one worker so channel state stays consistent.');
        }

        $server->maxConnections = $this->maxConnections;
        $server->idleTimeout = self::SERVER_IDLE_TIMEOUT;
        $server->frameTimeout = 15;
    }

    public function onConnect(ConnectionInterface &$connection): void
    {
        if ($connection instanceof TcpConnection) {
            $connection->maxPackageSize = $this->maxMessageBytes + 32_768;
        }
    }

    public function onWebSocketConnect(TcpConnection &$connection, HttpRequest $request): ?HttpResponse
    {
        $query = Signature::parseQuery($request->queryString());
        $path = $request->path();
        $expectedPath = '/app/' . $this->appKey;

        if ($query === null || $path !== $expectedPath || ($query['protocol'] ?? null) !== '7') {
            return new HttpResponse(400);
        }

        $connection->context->pusherSocketId = random_int(1, 2_147_483_647)
            . '.' . random_int(1, 2_147_483_647);
        $connection->context->pusherSubscriptions = [];

        return null;
    }

    public function onWebSocketConnected(TcpConnection &$connection, mixed $request = null): void
    {
        $socketId = (string)($connection->context->pusherSocketId ?? '');
        $this->sendProtocolEvent($connection, 'pusher:connection_established', [
            'socket_id' => $socketId,
            'activity_timeout' => self::ACTIVITY_TIMEOUT,
        ], doubleEncode: true);
    }

    public function onMessage(ConnectionInterface &$connection, mixed $request): void
    {
        if (!$connection instanceof TcpConnection) {
            return;
        }

        if ($request instanceof HttpRequest) {
            $this->handleHttpRequest($connection, $request);
            return;
        }

        if (is_string($request)) {
            $this->handleWebSocketMessage($connection, $request);
        }
    }

    public function onClose(ConnectionInterface &$connection): void
    {
        if (!$connection instanceof TcpConnection) {
            return;
        }

        $this->removeConnectionFromChannels($connection);
        unset($connection->context->pusherSubscriptions, $connection->context->pusherSocketId);
    }

    private function handleHttpRequest(TcpConnection $connection, HttpRequest $request): void
    {
        $path = $request->path();
        if ($path !== '/apps/' . $this->appId . '/events') {
            $connection->send($this->jsonResponse(404, ['error' => 'Not found.']));
            return;
        }
        if ($request->method() !== 'POST') {
            $connection->send($this->jsonResponse(405, ['error' => 'Method not allowed.']));
            return;
        }

        $body = $request->rawBody();
        if (strlen($body) > $this->maxMessageBytes + self::MAX_HTTP_REQUEST_OVERHEAD) {
            $connection->send($this->jsonResponse(413, ['error' => 'Request body is too large.']));
            return;
        }

        $query = Signature::parseQuery($request->queryString());
        if ($query === null || !$this->isAuthenticatedHttpRequest($request, $body, $query)) {
            $connection->send($this->jsonResponse(401, ['error' => 'Invalid API credentials or signature.']));
            return;
        }

        try {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $connection->send($this->jsonResponse(400, ['error' => 'Request body must be valid JSON.']));
            return;
        }

        if (!is_array($payload)) {
            $connection->send($this->jsonResponse(400, ['error' => 'Request body must be a JSON object.']));
            return;
        }

        $event = $payload['name'] ?? null;
        $channels = $payload['channels'] ?? (isset($payload['channel']) ? [$payload['channel']] : null);
        if (!$this->isValidEventName($event)
            || !array_key_exists('data', $payload)
            || !is_array($channels)
            || !array_is_list($channels)
            || count($channels) < 1
            || count($channels) > self::MAX_CHANNELS_PER_EVENT) {
            $connection->send($this->jsonResponse(400, ['error' => 'Invalid event name or channel list.']));
            return;
        }

        foreach ($channels as $channel) {
            if (!is_string($channel) || !$this->isValidChannelName($channel) || str_starts_with($channel, 'private-encrypted-')) {
                $connection->send($this->jsonResponse(400, ['error' => 'Invalid or unsupported channel name.']));
                return;
            }
        }

        try {
            $eventData = is_string($payload['data'] ?? null)
                ? $payload['data']
                : json_encode($payload['data'] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            $connection->send($this->jsonResponse(400, ['error' => 'Event data cannot be encoded as JSON.']));
            return;
        }

        if (strlen($eventData) > $this->maxMessageBytes) {
            $connection->send($this->jsonResponse(413, ['error' => 'Event data is too large.']));
            return;
        }
        $excludeSocketId = isset($payload['socket_id']) && is_string($payload['socket_id'])
            ? $payload['socket_id']
            : null;
        foreach (array_unique($channels) as $channel) {
            $this->broadcast($channel, $event, $eventData, $excludeSocketId);
        }

        $connection->send($this->jsonResponse(200, new \stdClass()));
    }

    /** @param array<string, string> $query */
    private function isAuthenticatedHttpRequest(HttpRequest $request, string $body, array $query): bool
    {
        $timestamp = $query['auth_timestamp'] ?? '';
        $signature = $query['auth_signature'] ?? '';
        if (($query['auth_key'] ?? null) !== $this->appKey
            || ($query['auth_version'] ?? null) !== '1.0'
            || !ctype_digit($timestamp)
            || abs(time() - (int)$timestamp) > self::HTTP_CLOCK_SKEW
            || !preg_match('/^[a-f0-9]{64}$/D', $signature)
            || !hash_equals(hash('md5', $body), $query['body_md5'] ?? '')) {
            return false;
        }

        $expected = Signature::httpApi($request->method(), $request->path(), $query, $this->appSecret);
        return hash_equals($expected, $signature);
    }

    private function handleWebSocketMessage(TcpConnection $connection, string $rawMessage): void
    {
        if (strlen($rawMessage) > $this->maxMessageBytes) {
            $this->closeWebSocket($connection, 1009, 'Message too large.');
            return;
        }

        try {
            $message = json_decode($rawMessage, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->closeWebSocket($connection, 1007, 'Message must be valid JSON.');
            return;
        }

        if (!is_array($message) || !is_string($message['event'] ?? null)) {
            $this->sendError($connection, 'Message must contain an event name.');
            return;
        }

        $event = $message['event'];
        $data = $message['data'] ?? [];
        if (str_starts_with($event, 'client-') && $this->allowClientEvents) {
            $this->handleClientEvent($connection, $event, $data, $message['channel'] ?? null);
            return;
        }
        if (is_string($data)) {
            try {
                $data = json_decode($data, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->sendError($connection, 'Event data must contain valid JSON.');
                return;
            }
        }
        if (!is_array($data)) {
            $this->sendError($connection, 'Event data must be a JSON object.');
            return;
        }

        if ($event === 'pusher:ping') {
            $this->sendProtocolEvent($connection, 'pusher:pong', new \stdClass());
            return;
        }
        if ($event === 'pusher:subscribe') {
            $this->subscribe($connection, $data);
            return;
        }
        if ($event === 'pusher:unsubscribe') {
            $channel = $data['channel'] ?? null;
            if (is_string($channel)) {
                $this->unsubscribe($connection, $channel);
            }
            return;
        }
        $this->sendError($connection, 'Unsupported event.');
    }

    /** @param array<string, mixed> $data */
    private function subscribe(TcpConnection $connection, array $data): void
    {
        $channel = $data['channel'] ?? null;
        if (!is_string($channel) || !$this->isValidChannelName($channel)) {
            $this->sendError($connection, 'Invalid channel name.');
            return;
        }
        if (str_starts_with($channel, 'private-encrypted-')
            || str_starts_with($channel, 'cache-')
            || str_starts_with($channel, 'private-cache-')
            || str_starts_with($channel, 'presence-cache-')) {
            $this->sendError($connection, 'Encrypted and cache channels are not supported.');
            return;
        }

        $subscriptions = $connection->context->pusherSubscriptions ?? [];
        if (isset($subscriptions[$channel])) {
            return;
        }
        if (count($subscriptions) >= self::MAX_SUBSCRIPTIONS_PER_CONNECTION) {
            $this->sendError($connection, 'A connection cannot subscribe to more than 100 channels.');
            return;
        }

        $socketId = (string)($connection->context->pusherSocketId ?? '');
        $presence = str_starts_with($channel, 'presence-');
        $private = $presence || str_starts_with($channel, 'private-');
        $channelData = null;
        $userId = null;
        $userInfo = null;
        $userInfoBytes = 0;
        $presenceDataBytes = 0;

        if ($private) {
            $auth = $data['auth'] ?? null;
            if (!is_string($auth)) {
                $this->sendError($connection, 'Private channels require an authorization signature.');
                return;
            }

            if ($presence) {
                $channelData = $data['channel_data'] ?? null;
                if (!is_string($channelData)) {
                    $this->sendError($connection, 'Presence channels require signed channel_data.');
                    return;
                }

                try {
                    $decodedChannelData = json_decode($channelData, false, 16, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    $this->sendError($connection, 'Presence channel_data must be valid JSON.');
                    return;
                }
                if (!($decodedChannelData instanceof \stdClass)
                    || !isset($decodedChannelData->user_id)
                    || (!is_string($decodedChannelData->user_id) && !is_int($decodedChannelData->user_id))) {
                    $this->sendError($connection, 'Presence channel_data must include a user_id.');
                    return;
                }

                $userId = (string)$decodedChannelData->user_id;
                $userInfo = $decodedChannelData->user_info ?? new \stdClass();
                if ($userId === '' || !($userInfo instanceof \stdClass)) {
                    $this->sendError($connection, 'Presence channel_data contains invalid user information.');
                    return;
                }

                try {
                    $userInfoBytes = strlen(json_encode(
                        $userInfo,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                    ));
                } catch (JsonException) {
                    $this->sendError($connection, 'Presence user information cannot be encoded as JSON.');
                    return;
                }
                $presenceDataBytes = strlen($channelData);
            }

            if (!Signature::verifyChannelAuthorization(
                $auth,
                $this->appKey,
                $this->appSecret,
                $socketId,
                $channel,
                $channelData,
            )) {
                $this->sendError($connection, 'Channel authorization failed.');
                return;
            }
        }

        if ($presence && $userInfoBytes > $this->maxPresenceUserInfoBytes) {
            $this->sendError($connection, 'Presence user information exceeds the configured byte limit.');
            return;
        }
        if ($presence && count($this->channels[$channel] ?? []) >= $this->maxPresenceSubscriptionsPerChannel) {
            $this->sendError($connection, 'Presence channel has reached the configured subscription limit.');
            return;
        }
        if ($presence && ($this->presenceSubscriptionCount >= $this->maxPresenceSubscriptions
            || $presenceDataBytes > $this->maxPresenceStateBytes - $this->presenceStateBytes)) {
            $this->sendError($connection, 'Pusher presence capacity has been reached.');
            return;
        }

        $connectionId = spl_object_id($connection);
        $subscriptions[$channel] = [
            'type' => $presence ? 'presence' : ($private ? 'private' : 'public'),
            'user_id' => $userId,
            'user_info' => $userInfo,
            'presence_bytes' => $presenceDataBytes,
        ];
        $connection->context->pusherSubscriptions = $subscriptions;
        $this->channels[$channel][$connectionId] = $connection;

        if ($presence) {
            $this->presenceSubscriptionCount++;
            $this->presenceStateBytes += $presenceDataBytes;
            $members = $this->presenceMembers($channel);
            $this->sendProtocolEvent($connection, 'pusher_internal:subscription_succeeded', [
                'presence' => [
                    'ids' => array_keys($members),
                    'hash' => $members,
                    'count' => count($members),
                ],
            ], $channel, doubleEncode: true);

            $memberWasAlreadyPresent = $this->otherPresenceConnectionExists($channel, $connectionId, (string)$userId);
            if (!$memberWasAlreadyPresent) {
                $this->broadcastPresence($channel, 'pusher_internal:member_added', [
                    'user_id' => $userId,
                    'user_info' => $userInfo,
                ], $connectionId);
            }
            return;
        }

        $this->sendProtocolEvent($connection, 'pusher_internal:subscription_succeeded', new \stdClass(), $channel, doubleEncode: true);
    }

    private function unsubscribe(TcpConnection $connection, string $channel): void
    {
        $subscriptions = $connection->context->pusherSubscriptions ?? [];
        $subscription = $subscriptions[$channel] ?? null;
        if ($subscription === null) {
            return;
        }

        $connectionId = spl_object_id($connection);
        unset($subscriptions[$channel]);
        $connection->context->pusherSubscriptions = $subscriptions;
        unset($this->channels[$channel][$connectionId]);

        if (($subscription['type'] ?? null) === 'presence') {
            $this->presenceSubscriptionCount--;
            $this->presenceStateBytes -= (int)($subscription['presence_bytes'] ?? 0);
        }

        if (($subscription['type'] ?? null) === 'presence'
            && !$this->otherPresenceConnectionExists($channel, $connectionId, (string)$subscription['user_id'])) {
            $this->broadcastPresence($channel, 'pusher_internal:member_removed', [
                'user_id' => (string)$subscription['user_id'],
            ]);
        }

        if (empty($this->channels[$channel])) {
            unset($this->channels[$channel]);
        }
    }

    private function removeConnectionFromChannels(TcpConnection $connection): void
    {
        $subscriptions = $connection->context->pusherSubscriptions ?? [];
        foreach ($subscriptions as $channel => $subscription) {
            $this->unsubscribe($connection, (string)$channel);
        }
    }

    /** @param array<string, mixed> $data */
    private function handleClientEvent(TcpConnection $connection, string $event, mixed $data, mixed $channel): void
    {
        if (!$this->isValidEventName($event)
            || !is_string($channel)
            || !isset($connection->context->pusherSubscriptions[$channel])
            || !in_array($connection->context->pusherSubscriptions[$channel]['type'], ['private', 'presence'], true)) {
            $this->sendError($connection, 'Client events require an authorized private or presence channel.');
            return;
        }

        try {
            $encodedData = is_string($data)
                ? $data
                : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            $this->sendError($connection, 'Client event data cannot be encoded as JSON.');
            return;
        }
        if (strlen($encodedData) > $this->maxMessageBytes) {
            $this->sendError($connection, 'Client event data is too large.');
            return;
        }

        $subscription = $connection->context->pusherSubscriptions[$channel];
        $eventData = ['event' => $event, 'channel' => $channel, 'data' => $encodedData];
        if (($subscription['type'] ?? null) === 'presence') {
            $eventData['user_id'] = (string)$subscription['user_id'];
        }
        $this->broadcastRaw($channel, $eventData, (string)($connection->context->pusherSocketId ?? ''));
    }

    private function broadcast(string $channel, string $event, string $data, ?string $excludeSocketId = null): void
    {
        $message = ['event' => $event, 'channel' => $channel, 'data' => $data];
        $this->broadcastRaw($channel, $message, $excludeSocketId);
    }

    /** @param array<string, mixed> $message */
    private function broadcastRaw(string $channel, array $message, ?string $excludeSocketId = null): void
    {
        $payload = $this->encodeJson($message);
        foreach ($this->channels[$channel] ?? [] as $connection) {
            if (($connection->context->pusherSocketId ?? null) === $excludeSocketId) {
                continue;
            }
            $connection->send($payload);
        }
    }

    /** @return array<string, mixed> */
    private function presenceMembers(string $channel): array
    {
        $members = [];
        foreach ($this->channels[$channel] ?? [] as $connection) {
            $subscriptions = $connection->context->pusherSubscriptions ?? [];
            $subscription = $subscriptions[$channel] ?? null;
            if (($subscription['type'] ?? null) !== 'presence') {
                continue;
            }
            $userId = (string)$subscription['user_id'];
            $members[$userId] = $subscription['user_info'];
        }

        return $members;
    }

    private function otherPresenceConnectionExists(string $channel, int $exceptConnectionId, string $userId): bool
    {
        foreach ($this->channels[$channel] ?? [] as $connectionId => $connection) {
            if ($connectionId === $exceptConnectionId) {
                continue;
            }
            $subscription = $connection->context->pusherSubscriptions[$channel] ?? null;
            if (($subscription['type'] ?? null) === 'presence' && (string)$subscription['user_id'] === $userId) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $data */
    private function broadcastPresence(string $channel, string $event, array $data, ?int $exceptConnectionId = null): void
    {
        $message = $this->encodeJson([
            'event' => $event,
            'channel' => $channel,
            'data' => $this->encodeJson($data),
        ]);

        foreach ($this->channels[$channel] ?? [] as $connectionId => $connection) {
            if ($connectionId !== $exceptConnectionId) {
                $connection->send($message);
            }
        }
    }

    /** @param array<string, mixed>|\stdClass $data */
    private function sendProtocolEvent(
        TcpConnection $connection,
        string $event,
        array|\stdClass $data,
        ?string $channel = null,
        bool $doubleEncode = false,
    ): void {
        $payload = [
            'event' => $event,
            'data' => $doubleEncode ? $this->encodeJson($data) : $data,
        ];
        if ($channel !== null) {
            $payload['channel'] = $channel;
        }

        $connection->send($this->encodeJson($payload));
    }

    private function sendError(TcpConnection $connection, string $message): void
    {
        $this->sendProtocolEvent($connection, 'pusher:error', [
            'message' => $message,
            'code' => 4000,
        ], doubleEncode: true);
    }

    private function closeWebSocket(TcpConnection $connection, int $code, string $reason): void
    {
        $connection->close(Websocket::frame(pack('n', $code) . $reason, 0x8), true);
    }

    /** @param array<string, mixed>|\stdClass $data */
    private function jsonResponse(int $status, array|\stdClass $data): HttpResponse
    {
        return new HttpResponse(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            $this->encodeJson($data),
        );
    }

    /** @param array<string, mixed>|\stdClass $value */
    private function encodeJson(array|\stdClass $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function isValidEventName(mixed $event): bool
    {
        return is_string($event)
            && strlen($event) <= self::MAX_EVENT_LENGTH
            && preg_match('/^[A-Za-z0-9_-]+$/D', $event) === 1
            && !str_starts_with($event, 'pusher_')
            && !str_starts_with($event, 'pusher:');
    }

    private function isValidChannelName(string $channel): bool
    {
        return strlen($channel) <= self::MAX_CHANNEL_LENGTH
            && preg_match('/^[A-Za-z0-9_\-=@,.;]+$/D', $channel) === 1;
    }
}

<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Triangle\Pusher;

final class Signature
{
    public static function channelAuthorization(
        string $appKey,
        string $appSecret,
        string $socketId,
        string $channel,
        ?string $channelData = null,
    ): string {
        $message = $socketId . ':' . $channel;
        if ($channelData !== null) {
            $message .= ':' . $channelData;
        }

        return $appKey . ':' . hash_hmac('sha256', $message, $appSecret);
    }

    public static function verifyChannelAuthorization(
        string $authorization,
        string $appKey,
        string $appSecret,
        string $socketId,
        string $channel,
        ?string $channelData = null,
    ): bool {
        $prefix = $appKey . ':';
        if (!str_starts_with($authorization, $prefix)) {
            return false;
        }

        $signature = substr($authorization, strlen($prefix));
        if (!preg_match('/^[a-f0-9]{64}$/D', $signature)) {
            return false;
        }

        $expected = self::channelAuthorization($appKey, $appSecret, $socketId, $channel, $channelData);
        return hash_equals(substr($expected, strlen($prefix)), $signature);
    }

    /** @param array<string, string> $parameters */
    public static function httpApi(
        string $method,
        string $path,
        array $parameters,
        string $appSecret,
    ): string {
        $normalized = [];
        foreach ($parameters as $key => $value) {
            $key = strtolower($key);
            if ($key !== 'auth_signature') {
                $normalized[$key] = $value;
            }
        }
        ksort($normalized, SORT_STRING);

        $query = [];
        foreach ($normalized as $key => $value) {
            $query[] = $key . '=' . $value;
        }

        $payload = strtoupper($method) . "\n" . $path . "\n" . implode('&', $query);
        return hash_hmac('sha256', $payload, $appSecret);
    }

    /** @return array<string, string>|null */
    public static function parseQuery(string $query): ?array
    {
        if ($query === '') {
            return [];
        }

        $parameters = [];
        foreach (explode('&', $query) as $part) {
            if ($part === '') {
                return null;
            }

            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $key = strtolower(urldecode($key));
            $value = urldecode($value);
            if ($key === '' || array_key_exists($key, $parameters)) {
                return null;
            }

            $parameters[$key] = $value;
        }

        return $parameters;
    }
}

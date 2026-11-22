<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Triangle\Pusher\Tests;

use PHPUnit\Framework\TestCase;
use Triangle\Pusher\Signature;

final class SignatureTest extends TestCase
{
    private const KEY = 'app-key';
    private const SECRET = 'a sufficiently long test secret';

    public function testPrivateChannelAuthorizationVerifiesAndRejectsForgedSignatures(): void
    {
        $authorization = Signature::channelAuthorization(
            self::KEY,
            self::SECRET,
            '123.456',
            'private-orders',
        );

        self::assertTrue(Signature::verifyChannelAuthorization(
            $authorization,
            self::KEY,
            self::SECRET,
            '123.456',
            'private-orders',
        ));
        self::assertFalse(Signature::verifyChannelAuthorization(
            $authorization,
            self::KEY,
            self::SECRET,
            '123.456',
            'private-admin',
        ));
        self::assertFalse(Signature::verifyChannelAuthorization(
            self::KEY . ':' . str_repeat('0', 64),
            self::KEY,
            self::SECRET,
            '123.456',
            'private-orders',
        ));
    }

    public function testPresenceAuthorizationCoversExactChannelData(): void
    {
        $channelData = '{"user_id":"u-1","user_info":{"name":"Ada"}}';
        $authorization = Signature::channelAuthorization(
            self::KEY,
            self::SECRET,
            '123.456',
            'presence-room',
            $channelData,
        );

        self::assertTrue(Signature::verifyChannelAuthorization(
            $authorization,
            self::KEY,
            self::SECRET,
            '123.456',
            'presence-room',
            $channelData,
        ));
        self::assertFalse(Signature::verifyChannelAuthorization(
            $authorization,
            self::KEY,
            self::SECRET,
            '123.456',
            'presence-room',
            '{"user_id":"u-2"}',
        ));
    }

    public function testHttpApiSignatureExcludesSignatureAndSortsNormalizedKeys(): void
    {
        $parameters = [
            'auth_version' => '1.0',
            'auth_key' => self::KEY,
            'auth_timestamp' => '1730000000',
            'body_md5' => 'd41d8cd98f00b204e9800998ecf8427e',
        ];
        $signature = Signature::httpApi('post', '/apps/42/events', $parameters, self::SECRET);
        $parameters['auth_signature'] = $signature;
        self::assertSame($signature, Signature::httpApi('POST', '/apps/42/events', $parameters, self::SECRET));
        self::assertNotSame($signature, Signature::httpApi('POST', '/apps/42/other', $parameters, self::SECRET));
    }

    public function testRestApiSignatureMatchesPusherWorkedExample(): void
    {
        $signature = Signature::httpApi('POST', '/apps/3/events', [
            'auth_key' => '278d425bdf160c739803',
            'auth_timestamp' => '1353088179',
            'auth_version' => '1.0',
            'body_md5' => 'ec365a775a4cd0599faeb73354201b6f',
        ], '7ad3773142a6692b25b8');

        self::assertSame('da454824c97ba181a32ccc17a72625ba02771f50b50e1e7430e47a1f3f457e6c', $signature);
    }

    public function testQueryParserRejectsDuplicateKeysRegardlessOfCase(): void
    {
        self::assertNull(Signature::parseQuery('auth_key=a&AUTH_KEY=b'));
        self::assertSame(['auth_key' => 'a b'], Signature::parseQuery('AUTH_KEY=a+b'));
        self::assertNull(Signature::parseQuery('a=1&&b=2'));
    }
}

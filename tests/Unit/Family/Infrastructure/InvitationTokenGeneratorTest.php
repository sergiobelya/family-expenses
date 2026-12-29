<?php

declare(strict_types=1);

namespace App\Tests\Unit\Family\Infrastructure;

use App\Family\Infrastructure\Security\InvitationTokenGenerator;
use PHPUnit\Framework\TestCase;

final class InvitationTokenGeneratorTest extends TestCase
{
    public function testTokenIsStableForAnIdempotencyKeyAndDistinctAcrossKeys(): void
    {
        $generator = new InvitationTokenGenerator('test-application-secret');

        $first = $generator->generateToken('telegram-update:42:family.invitation.create');

        self::assertSame($first, $generator->generateToken('telegram-update:42:family.invitation.create'));
        self::assertNotSame($first, $generator->generateToken('telegram-update:43:family.invitation.create'));
        self::assertSame(32, strlen($first));
    }

    public function testUnkeyedTokenRemainsRandom(): void
    {
        $generator = new InvitationTokenGenerator('test-application-secret');

        self::assertNotSame($generator->generateToken(), $generator->generateToken());
    }
}

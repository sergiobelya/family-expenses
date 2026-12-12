<?php

namespace App\Tests\Unit\Application\Family\Security;

use App\Family\Application\Security\InvitationTokenHasher;
use PHPUnit\Framework\TestCase;

final class InvitationTokenHasherTest extends TestCase
{
    public function testHashesTheTrimmedTokenDeterministically(): void
    {
        $hasher = new InvitationTokenHasher();
        $rawToken = "  invitation-token\n";

        self::assertSame(hash('sha256', 'invitation-token'), $hasher->hash($rawToken));
        self::assertSame($hasher->hash($rawToken), $hasher->hash($rawToken));
    }
}

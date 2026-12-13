<?php

namespace App\Family\Infrastructure\Security;

use App\Family\Application\Security\InvitationTokenGeneratorInterface;

final readonly class InvitationTokenGenerator implements InvitationTokenGeneratorInterface
{
    #[\Override]
    public function generateToken(): string
    {
        return bin2hex(random_bytes(16));
    }
}

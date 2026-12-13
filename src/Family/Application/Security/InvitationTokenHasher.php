<?php

namespace App\Family\Application\Security;

final readonly class InvitationTokenHasher
{
    public function hash(string $rawToken): string
    {
        return hash('sha256', trim($rawToken));
    }
}

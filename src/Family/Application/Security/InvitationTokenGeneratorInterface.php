<?php

namespace App\Family\Application\Security;

interface InvitationTokenGeneratorInterface
{
    public function generateToken(?string $idempotencyKey = null): string;
}

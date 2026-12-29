<?php

namespace App\Family\Infrastructure\Security;

use App\Family\Application\Security\InvitationTokenGeneratorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class InvitationTokenGenerator implements InvitationTokenGeneratorInterface
{
    public function __construct(#[Autowire('%kernel.secret%')] private string $secret) {}

    #[\Override]
    public function generateToken(?string $idempotencyKey = null): string
    {
        if ($idempotencyKey === null) {
            return bin2hex(random_bytes(16));
        }

        return bin2hex(substr(hash_hmac('sha256', $idempotencyKey, $this->secret, true), 0, 16));
    }
}

<?php

namespace App\Family\Application\Command;

use App\Core\Domain\ValueObject\InvitationId;

final readonly class CreateInvitationResult
{
    public function __construct(
        public InvitationId $invitationId,
        public string $rawToken,
        public ?int $maxUses,
    ) {}
}

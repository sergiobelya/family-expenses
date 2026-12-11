<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\InvitationId;
use App\Family\Domain\Entity\Invitation;
use DateTimeImmutable;

final readonly class FamilyInvitationView
{
    public function __construct(
        public InvitationId $invitationId,
        public DateTimeImmutable $expiresAt,
        public ?int $maxUses,
        public int $usesCount,
        public FamilyInvitationStatus $status,
    ) {}

    public static function fromInvitation(
        Invitation $invitation,
        int $usesCount,
        DateTimeImmutable $now,
    ): self {
        $status = match (true) {
            $invitation->isRevoked() => FamilyInvitationStatus::REVOKED,
            $invitation->isExpired($now) => FamilyInvitationStatus::EXPIRED,
            $invitation->getMaxUses() !== null && $usesCount >= $invitation->getMaxUses() => FamilyInvitationStatus::FULLY_USED,
            default => FamilyInvitationStatus::ACTIVE,
        };

        return new self(
            invitationId: $invitation->getId(),
            expiresAt: $invitation->getExpiresAt(),
            maxUses: $invitation->getMaxUses(),
            usesCount: $usesCount,
            status: $status,
        );
    }
}

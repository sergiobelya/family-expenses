<?php

namespace App\Family\Domain\Event;

use App\Core\Domain\Event\AuditableEventInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\InvitationId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;
use DateTimeZone;

final readonly class InvitationCreated implements AuditableEventInterface
{
    private DateTimeImmutable $occurredAt;

    public function __construct(
        public InvitationId $invitationId,
        public FamilyId $familyId,
        public UserId $createdByUserId,
        public DateTimeImmutable $expiresAt,
        public ?int $maxUses,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    #[\Override]
    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    #[\Override]
    public function getFamilyId(): FamilyId
    {
        return $this->familyId;
    }

    #[\Override]
    public function getActorUserId(): UserId
    {
        return $this->createdByUserId;
    }

    #[\Override]
    public function getEntityType(): string
    {
        return 'invitation';
    }

    #[\Override]
    public function getEntityId(): string
    {
        return (string) $this->invitationId;
    }

    #[\Override]
    public function getAction(): string
    {
        return 'invitation.created';
    }

    #[\Override]
    public function getBeforeData(): ?array
    {
        return null;
    }

    #[\Override]
    public function getAfterData(): array
    {
        return [
            'id' => (string) $this->invitationId,
            'family_id' => (string) $this->familyId,
            'expires_at' => $this->expiresAt->format(\DateTimeInterface::ATOM),
            'max_uses' => $this->maxUses,
        ];
    }

}

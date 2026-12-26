<?php

namespace App\Family\Domain\Event;

use App\Core\Domain\Event\AuditableEventInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;
use DateTimeZone;

final readonly class FamilyMemberDeactivated implements AuditableEventInterface
{
    private DateTimeImmutable $occurredAt;

    public function __construct(
        public FamilyMemberId $memberId,
        public FamilyId $familyId,
        public UserId $memberUserId,
        public UserId $actorUserId,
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
        return $this->actorUserId;
    }

    #[\Override]
    public function getEntityType(): string
    {
        return 'family_member';
    }

    #[\Override]
    public function getEntityId(): string
    {
        return (string) $this->memberId;
    }

    #[\Override]
    public function getAction(): string
    {
        return 'family.member_deactivated';
    }

    #[\Override]
    public function getBeforeData(): array
    {
        return ['status' => 'active'];
    }

    #[\Override]
    public function getAfterData(): array
    {
        return [
            'status' => 'inactive',
            'user_id' => (string) $this->memberUserId,
        ];
    }
}

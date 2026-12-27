<?php

namespace App\Family\Domain\Entity;

use App\Core\Domain\Aggregate\AggregateRoot;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\InvitationId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Enum\FamilyMemberStatus;
use App\Family\Domain\Event\FamilyMemberDeactivated;
use App\Family\Domain\Event\MemberJoined;
use DateTimeImmutable;
use DateTimeZone;

final class FamilyMember extends AggregateRoot
{
    private FamilyMemberId $id;
    private FamilyId $familyId;
    private UserId $userId;
    private FamilyMemberStatus $status;
    private DateTimeImmutable $joinedAt;
    private DateTimeImmutable $createdAt;

    private function __construct(
        FamilyId $familyId,
        UserId $userId,
        FamilyMemberStatus $status = FamilyMemberStatus::ACTIVE,
        ?FamilyMemberId $id = null,
        ?DateTimeImmutable $now = null,
    ) {
        $this->id = $id ?? FamilyMemberId::generate();
        $this->familyId = $familyId;
        $this->userId = $userId;
        $this->status = $status;
        $this->joinedAt = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->createdAt = $this->joinedAt;
    }

    public static function join(
        FamilyId $familyId,
        UserId $userId,
        ?InvitationId $invitationId = null,
        FamilyMemberStatus $status = FamilyMemberStatus::ACTIVE,
        ?FamilyMemberId $id = null,
        ?DateTimeImmutable $now = null,
    ): self {
        $member = new self($familyId, $userId, $status, $id, $now);
        $member->recordEvent(new MemberJoined(
            memberId: $member->getId(),
            familyId: $familyId,
            userId: $userId,
            invitationId: $invitationId,
            occurredAt: $member->getJoinedAt(),
        ));

        return $member;
    }

    public function getId(): FamilyMemberId
    {
        return $this->id;
    }

    public function getFamilyId(): FamilyId
    {
        return $this->familyId;
    }

    public function getUserId(): UserId
    {
        return $this->userId;
    }

    public function getStatus(): FamilyMemberStatus
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === FamilyMemberStatus::ACTIVE;
    }

    public function deactivate(UserId $actorUserId, ?DateTimeImmutable $now = null): void
    {
        if (!$this->isActive()) {
            return;
        }

        $occurredAt = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->status = FamilyMemberStatus::INACTIVE;
        $this->recordEvent(new FamilyMemberDeactivated(
            memberId: $this->id,
            familyId: $this->familyId,
            memberUserId: $this->userId,
            actorUserId: $actorUserId,
            occurredAt: $occurredAt,
        ));
    }

    public function reactivate(?InvitationId $invitationId = null, ?DateTimeImmutable $now = null): void
    {
        if ($this->isActive()) {
            return;
        }

        $this->status = FamilyMemberStatus::ACTIVE;
        $this->joinedAt = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->recordEvent(new MemberJoined(
            memberId: $this->id,
            familyId: $this->familyId,
            userId: $this->userId,
            invitationId: $invitationId,
            occurredAt: $this->joinedAt,
        ));
    }

    public function getJoinedAt(): DateTimeImmutable
    {
        return $this->joinedAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}

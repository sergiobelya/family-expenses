<?php

namespace App\Tests\Unit\Domain\Family\Entity;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\InvitationId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Enum\FamilyMemberStatus;
use App\Family\Domain\Event\FamilyMemberDeactivated;
use App\Family\Domain\Event\MemberJoined;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class FamilyMemberTest extends TestCase
{
    public function testDeactivationIsAuditedAndIdempotent(): void
    {
        $familyId = FamilyId::generate();
        $memberUserId = UserId::generate();
        $actorUserId = UserId::generate();
        $member = FamilyMember::join($familyId, $memberUserId);
        iterator_to_array($member->releaseEvents());
        $occurredAt = new DateTimeImmutable('2026-01-02T03:04:05+00:00');

        $member->deactivate($actorUserId, $occurredAt);
        $events = array_values(iterator_to_array($member->releaseEvents()));

        self::assertSame(FamilyMemberStatus::INACTIVE, $member->getStatus());
        self::assertCount(1, $events);
        self::assertInstanceOf(FamilyMemberDeactivated::class, $events[0]);
        self::assertTrue($familyId->equals($events[0]->familyId));
        self::assertTrue($member->getId()->equals($events[0]->memberId));
        self::assertTrue($memberUserId->equals($events[0]->memberUserId));
        self::assertTrue($actorUserId->equals($events[0]->getActorUserId()));
        self::assertSame('family.member_deactivated', $events[0]->getAction());
        self::assertSame(['status' => 'active'], $events[0]->getBeforeData());
        self::assertSame(['status' => 'inactive', 'user_id' => (string) $memberUserId], $events[0]->getAfterData());

        $member->deactivate($actorUserId, $occurredAt);

        self::assertCount(0, iterator_to_array($member->releaseEvents()));
    }

    public function testReactivationKeepsMembershipIdentityAndRecordsJoinEvent(): void
    {
        $familyId = FamilyId::generate();
        $memberUserId = UserId::generate();
        $memberId = FamilyMemberId::generate();
        $joinedAt = new DateTimeImmutable('2026-01-01T10:00:00+00:00');
        $member = FamilyMember::join(
            familyId: $familyId,
            userId: $memberUserId,
            status: FamilyMemberStatus::INACTIVE,
            id: $memberId,
            now: $joinedAt,
        );
        iterator_to_array($member->releaseEvents());
        $invitationId = InvitationId::generate();
        $reactivatedAt = new DateTimeImmutable('2026-02-01T10:00:00+00:00');

        $member->reactivate($invitationId, $reactivatedAt);

        self::assertTrue($memberId->equals($member->getId()));
        self::assertSame(FamilyMemberStatus::ACTIVE, $member->getStatus());
        self::assertSame($reactivatedAt, $member->getJoinedAt());
        $events = array_values(iterator_to_array($member->releaseEvents()));
        self::assertCount(1, $events);
        self::assertInstanceOf(MemberJoined::class, $events[0]);
        self::assertNotNull($events[0]->invitationId);
        self::assertTrue($invitationId->equals($events[0]->invitationId));
    }
}

<?php

namespace App\Tests\Unit\Application\Family\Command;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\DeactivateFamilyMemberCommand;
use App\Family\Application\Command\DeactivateFamilyMemberHandler;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Enum\FamilyMemberStatus;
use App\Family\Domain\Exception\CannotDeactivateLastFamilyMemberException;
use App\Family\Domain\Exception\FamilyMemberNotFoundException;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class DeactivateFamilyMemberHandlerTest extends TestCase
{
    /** @return array{MockObject&FamilyRepositoryInterface, MockObject&FamilyMemberRepositoryInterface} */
    private function repositories(): array
    {
        $families = $this->createMock(FamilyRepositoryInterface::class);
        $families->method('lockForMembershipMutation')->willReturn(true);

        return [$families, $this->createMock(FamilyMemberRepositoryInterface::class)];
    }

    public function testDeactivatesFamilyScopedActiveMemberAndReturnsTargetUser(): void
    {
        [$families, $members] = $this->repositories();
        $familyId = FamilyId::generate();
        $actorId = UserId::generate();
        $targetId = UserId::generate();
        $member = FamilyMember::join($familyId, $targetId);
        iterator_to_array($member->releaseEvents());
        $members->expects(self::once())->method('isMember')->with($familyId, $actorId)->willReturn(true);
        $members->expects(self::once())
            ->method('findActiveByFamilyAndMemberId')
            ->with($familyId, $member->getId())
            ->willReturn($member);
        $members->expects(self::once())->method('countActiveByFamily')->with($familyId)->willReturn(2);
        $members->expects(self::once())->method('save')->with(self::identicalTo($member));

        $result = (new DeactivateFamilyMemberHandler($families, $members))(new DeactivateFamilyMemberCommand(
            $familyId,
            $member->getId(),
            $actorId,
        ));

        self::assertSame(FamilyMemberStatus::INACTIVE, $member->getStatus());
        self::assertTrue($targetId->equals($result->deactivatedUserId));
    }

    public function testRejectsActorWhoIsNotAnActiveFamilyMember(): void
    {
        [$families, $members] = $this->repositories();
        $familyId = FamilyId::generate();
        $actorId = UserId::generate();
        $memberId = FamilyMemberId::generate();
        $members->expects(self::once())->method('isMember')->with($familyId, $actorId)->willReturn(false);
        $members->expects(self::never())->method('findActiveByFamilyAndMemberId');
        $members->expects(self::never())->method('save');

        $this->expectException(NotFamilyMemberException::class);
        (new DeactivateFamilyMemberHandler($families, $members))(new DeactivateFamilyMemberCommand(
            $familyId,
            $memberId,
            $actorId,
        ));
    }

    public function testRejectsStaleOrAlreadyDeactivatedTarget(): void
    {
        [$families, $members] = $this->repositories();
        $familyId = FamilyId::generate();
        $actorId = UserId::generate();
        $memberId = FamilyMemberId::generate();
        $members->method('isMember')->willReturn(true);
        $members->expects(self::once())->method('findActiveByFamilyAndMemberId')->willReturn(null);
        $members->expects(self::never())->method('countActiveByFamily');
        $members->expects(self::never())->method('save');

        $this->expectException(FamilyMemberNotFoundException::class);
        (new DeactivateFamilyMemberHandler($families, $members))(new DeactivateFamilyMemberCommand(
            $familyId,
            $memberId,
            $actorId,
        ));
    }

    public function testDoesNotDeactivateTheLastActiveMember(): void
    {
        [$families, $members] = $this->repositories();
        $familyId = FamilyId::generate();
        $actorId = UserId::generate();
        $member = FamilyMember::join($familyId, $actorId);
        $members->method('isMember')->willReturn(true);
        $members->method('findActiveByFamilyAndMemberId')->willReturn($member);
        $members->expects(self::once())->method('countActiveByFamily')->with($familyId)->willReturn(1);
        $members->expects(self::never())->method('save');

        $this->expectException(CannotDeactivateLastFamilyMemberException::class);
        (new DeactivateFamilyMemberHandler($families, $members))(new DeactivateFamilyMemberCommand(
            $familyId,
            $member->getId(),
            $actorId,
        ));
    }
}

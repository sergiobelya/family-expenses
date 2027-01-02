<?php

namespace App\Tests\Unit\Application\Family\Command;

use App\Family\Application\Command\JoinFamilyByInvitationCommand;
use App\Family\Application\Command\JoinFamilyByInvitationHandler;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Enum\FamilyMemberStatus;
use App\Family\Domain\Event\MemberJoined;
use App\Family\Domain\Exception\InvitationExpiredException;
use App\Family\Domain\Exception\InvitationLimitExceededException;
use App\Family\Domain\Exception\InvitationRevokedException;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Family\Domain\Repository\InvitationUseRepositoryInterface;
use App\Family\Application\Security\InvitationTokenHasher;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Uid\Uuid;

class JoinFamilyByInvitationHandlerTest extends TestCase
{
    /**
     * @return array{
     *     MockObject&FamilyRepositoryInterface,
     *     MockObject&FamilyMemberRepositoryInterface,
     *     MockObject&InvitationRepositoryInterface,
     *     MockObject&InvitationUseRepositoryInterface,
     *     InvitationTokenHasher
     * }
     */
    private function createDependencies(): array
    {
        $familyRepository = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepository->method('lockForMembershipMutation')->willReturn(true);
        $familyMemberRepository = $this->createMock(FamilyMemberRepositoryInterface::class);

        return [
            $familyRepository,
            $familyMemberRepository,
            $this->createMock(InvitationRepositoryInterface::class),
            $this->createMock(InvitationUseRepositoryInterface::class),
            new InvitationTokenHasher(),
        ];
    }

    private function configureInvitationLookup(
        InvitationRepositoryInterface&MockObject $invitationRepository,
        FamilyId $familyId,
        string $tokenHash,
        ?Invitation $invitation,
    ): void {
        $invitationRepository->method('findFamilyIdByTokenHash')->with($tokenHash)->willReturn($familyId);
        $invitationRepository->method('findByFamilyAndTokenHashForUpdate')
            ->with($familyId, $tokenHash)
            ->willReturn($invitation);
    }

    public function testJoinSuccess(): void
    {
        [$familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen] = $this->createDependencies();

        $userId = new UserId(Uuid::v7());
        $family = Family::create('My Family', new Timezone('Europe/Warsaw'), new CurrencyCode('PLN'), new CurrencyCode('PLN'));
        $rawToken = 'token123';
        $tokenHash = $tokenGen->hash($rawToken);

        $invitation = Invitation::create($family->getId(), new UserId(Uuid::v7()), $tokenHash, maxUses: 2);

        $this->configureInvitationLookup($invRepo, $family->getId(), $tokenHash, $invitation);
        $familyRepo->method('findById')->with($family->getId())->willReturn($family);
        $memberRepo->method('findByFamilyAndUserIncludingInactive')->willReturn(null);
        $useRepo->method('insertIfUnderLimit')->willReturn(true);

        $memberRepo->expects($this->once())->method('save')->with($this->isInstanceOf(FamilyMember::class));

        $handler = new JoinFamilyByInvitationHandler($familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen);

        $result = $handler(new JoinFamilyByInvitationCommand($rawToken, $userId));

        $this->assertTrue($family->getId()->equals($result->familyId));
        $this->assertSame((string) $family->getName(), $result->familyName);
        $this->assertFalse($result->alreadyMember);
    }

    public function testJoinWhenAlreadyMemberDoesNotConsumeUse(): void
    {
        [$familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen] = $this->createDependencies();

        $userId = new UserId(Uuid::v7());
        $family = Family::create('My Family', new Timezone('Europe/Warsaw'), new CurrencyCode('PLN'), new CurrencyCode('PLN'));
        $rawToken = 'token123';
        $tokenHash = $tokenGen->hash($rawToken);

        $invitation = Invitation::create($family->getId(), new UserId(Uuid::v7()), $tokenHash, maxUses: 1);

        $this->configureInvitationLookup($invRepo, $family->getId(), $tokenHash, $invitation);
        $familyRepo->method('findById')->with($family->getId())->willReturn($family);
        $memberRepo->method('findByFamilyAndUserIncludingInactive')->with($family->getId(), $userId)->willReturn(
            FamilyMember::join($family->getId(), $userId),
        );

        // No new invitation use or member saved!
        $useRepo->expects($this->never())->method('insertIfUnderLimit');
        $memberRepo->expects($this->never())->method('save');

        $handler = new JoinFamilyByInvitationHandler($familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen);

        $result = $handler(new JoinFamilyByInvitationCommand($rawToken, $userId));

        $this->assertTrue($family->getId()->equals($result->familyId));
        $this->assertTrue($result->alreadyMember);
    }

    public function testJoinWithNewInvitationReactivatesExistingMembership(): void
    {
        [$familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen] = $this->createDependencies();
        $userId = new UserId(Uuid::v7());
        $family = Family::create('My Family', new Timezone('Europe/Warsaw'), new CurrencyCode('PLN'), new CurrencyCode('PLN'));
        $rawToken = 'token123';
        $tokenHash = $tokenGen->hash($rawToken);
        $invitation = Invitation::create($family->getId(), new UserId(Uuid::v7()), $tokenHash, maxUses: 2);
        $joinedAt = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');
        $membership = FamilyMember::join(
            familyId: $family->getId(),
            userId: $userId,
            status: FamilyMemberStatus::INACTIVE,
            now: $joinedAt,
        );
        iterator_to_array($membership->releaseEvents());

        $this->configureInvitationLookup($invRepo, $family->getId(), $tokenHash, $invitation);
        $familyRepo->method('findById')->with($family->getId())->willReturn($family);
        $memberRepo->method('findByFamilyAndUserIncludingInactive')->with($family->getId(), $userId)->willReturn($membership);
        $useRepo->method('insertIfUnderLimit')->willReturn(true);
        $memberRepo->expects($this->once())->method('save')->with($this->identicalTo($membership));

        $handler = new JoinFamilyByInvitationHandler($familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen);
        $result = $handler(new JoinFamilyByInvitationCommand($rawToken, $userId));

        self::assertFalse($result->alreadyMember);
        self::assertTrue($family->getId()->equals($result->familyId));
        self::assertTrue($membership->isActive());
        self::assertGreaterThan($joinedAt, $membership->getJoinedAt());
        $events = array_values(iterator_to_array($membership->releaseEvents()));
        self::assertCount(1, $events);
        self::assertInstanceOf(MemberJoined::class, $events[0]);
        self::assertNotNull($events[0]->invitationId);
        self::assertTrue($invitation->getId()->equals($events[0]->invitationId));
    }

    public function testJoinRevokedThrowsException(): void
    {
        [$familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen] = $this->createDependencies();

        $userId = new UserId(Uuid::v7());
        $family = Family::create('My Family', new Timezone('Europe/Warsaw'), new CurrencyCode('PLN'), new CurrencyCode('PLN'));
        $rawToken = 'token123';
        $tokenHash = $tokenGen->hash($rawToken);

        $invitation = Invitation::create($family->getId(), new UserId(Uuid::v7()), $tokenHash);
        $invitation->revoke();

        $this->configureInvitationLookup($invRepo, $family->getId(), $tokenHash, $invitation);
        $familyRepo->method('findById')->willReturn($family);
        $memberRepo->method('findByFamilyAndUserIncludingInactive')->willReturn(null);

        $handler = new JoinFamilyByInvitationHandler($familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen);

        $this->expectException(InvitationRevokedException::class);
        $handler(new JoinFamilyByInvitationCommand($rawToken, $userId));
    }

    public function testJoinLimitExceededThrowsException(): void
    {
        [$familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen] = $this->createDependencies();

        $userId = new UserId(Uuid::v7());
        $family = Family::create('My Family', new Timezone('Europe/Warsaw'), new CurrencyCode('PLN'), new CurrencyCode('PLN'));
        $rawToken = 'token123';
        $tokenHash = $tokenGen->hash($rawToken);

        $invitation = Invitation::create($family->getId(), new UserId(Uuid::v7()), $tokenHash, maxUses: 1);

        $this->configureInvitationLookup($invRepo, $family->getId(), $tokenHash, $invitation);
        $familyRepo->method('findById')->willReturn($family);
        $memberRepo->method('findByFamilyAndUserIncludingInactive')->willReturn(null);
        $useRepo->method('insertIfUnderLimit')->willReturn(false); // Insert failed
        $useRepo->method('countByInvitationId')->willReturn(1); // Count equals maxUses (1)

        $handler = new JoinFamilyByInvitationHandler($familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen);

        $this->expectException(InvitationLimitExceededException::class);
        $handler(new JoinFamilyByInvitationCommand($rawToken, $userId));
    }

    public function testJoinExpiredInvitationThrowsException(): void
    {
        [$familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen] = $this->createDependencies();

        $userId = new UserId(Uuid::v7());
        $family = Family::create('My Family', new Timezone('Europe/Warsaw'), new CurrencyCode('PLN'), new CurrencyCode('PLN'));
        $rawToken = 'token123';
        $tokenHash = $tokenGen->hash($rawToken);
        $createdAt = new \DateTimeImmutable('-2 days');
        $invitation = Invitation::create(
            $family->getId(),
            new UserId(Uuid::v7()),
            $tokenHash,
            expiresAt: $createdAt->modify('+1 hour'),
            now: $createdAt,
        );

        $this->configureInvitationLookup($invRepo, $family->getId(), $tokenHash, $invitation);
        $familyRepo->method('findById')->willReturn($family);
        $memberRepo->method('findByFamilyAndUserIncludingInactive')->willReturn(null);

        $handler = new JoinFamilyByInvitationHandler($familyRepo, $memberRepo, $invRepo, $useRepo, $tokenGen);

        $this->expectException(InvitationExpiredException::class);
        $handler(new JoinFamilyByInvitationCommand($rawToken, $userId));
    }
}

<?php

namespace App\Tests\Unit\Application\Family\Query;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Query\GetJoinInvitationPreviewHandler;
use App\Family\Application\Query\GetJoinInvitationPreviewQuery;
use App\Family\Application\Query\JoinInvitationPreview;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Family\Domain\Repository\InvitationUseRepositoryInterface;
use App\Family\Infrastructure\Security\InvitationTokenGenerator;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class GetJoinInvitationPreviewHandlerTest extends TestCase
{
    public function testReturnsFamilyDetailsAndMembershipForAvailableInvitation(): void
    {
        $tokenGenerator = new InvitationTokenGenerator();
        $token = 'plain-token';
        $family = $this->family();
        $userId = UserId::generate();
        $invitation = Invitation::create(
            $family->getId(),
            UserId::generate(),
            $tokenGenerator->hashToken($token),
            maxUses: 2,
        );

        $invitationRepository = $this->createMock(InvitationRepositoryInterface::class);
        $invitationRepository->expects(self::once())
            ->method('findByTokenHash')
            ->with($tokenGenerator->hashToken($token))
            ->willReturn($invitation);
        $invitationUseRepository = $this->createMock(InvitationUseRepositoryInterface::class);
        $invitationUseRepository->expects(self::once())
            ->method('countByInvitationId')
            ->with($family->getId(), $invitation->getId())
            ->willReturn(1);
        $familyRepository = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepository->expects(self::once())->method('findById')->with($family->getId())->willReturn($family);
        $familyMemberRepository = $this->createMock(FamilyMemberRepositoryInterface::class);
        $familyMemberRepository->expects(self::once())
            ->method('isMember')
            ->with($family->getId(), $userId)
            ->willReturn(true);

        $handler = new GetJoinInvitationPreviewHandler(
            $invitationRepository,
            $invitationUseRepository,
            $familyRepository,
            $familyMemberRepository,
            $tokenGenerator,
        );

        $preview = $handler(new GetJoinInvitationPreviewQuery($token, $userId));

        self::assertInstanceOf(JoinInvitationPreview::class, $preview);
        self::assertTrue($family->getId()->equals($preview->familyId));
        self::assertSame((string) $family->getName(), $preview->familyName);
        self::assertTrue($preview->alreadyMember);
    }

    public function testExpiredInvitationDoesNotProducePreview(): void
    {
        $tokenGenerator = new InvitationTokenGenerator();
        $token = 'expired-token';
        $family = $this->family();
        $createdAt = new DateTimeImmutable('-2 days');
        $invitation = Invitation::create(
            $family->getId(),
            UserId::generate(),
            $tokenGenerator->hashToken($token),
            expiresAt: $createdAt->modify('+1 hour'),
            now: $createdAt,
        );
        $invitationRepository = $this->createMock(InvitationRepositoryInterface::class);
        $invitationRepository->method('findByTokenHash')->willReturn($invitation);

        $handler = new GetJoinInvitationPreviewHandler(
            $invitationRepository,
            $this->createMock(InvitationUseRepositoryInterface::class),
            $this->createMock(FamilyRepositoryInterface::class),
            $this->createMock(FamilyMemberRepositoryInterface::class),
            $tokenGenerator,
        );

        self::assertNull($handler(new GetJoinInvitationPreviewQuery($token, UserId::generate())));
    }

    public function testExhaustedInvitationDoesNotProducePreview(): void
    {
        $tokenGenerator = new InvitationTokenGenerator();
        $token = 'exhausted-token';
        $family = $this->family();
        $invitation = Invitation::create(
            $family->getId(),
            UserId::generate(),
            $tokenGenerator->hashToken($token),
            maxUses: 1,
        );
        $invitationRepository = $this->createMock(InvitationRepositoryInterface::class);
        $invitationRepository->method('findByTokenHash')->willReturn($invitation);
        $invitationUseRepository = $this->createMock(InvitationUseRepositoryInterface::class);
        $invitationUseRepository->expects(self::once())
            ->method('countByInvitationId')
            ->with($family->getId(), $invitation->getId())
            ->willReturn(1);
        $familyRepository = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepository->expects(self::never())->method('findById');

        $handler = new GetJoinInvitationPreviewHandler(
            $invitationRepository,
            $invitationUseRepository,
            $familyRepository,
            $this->createMock(FamilyMemberRepositoryInterface::class),
            $tokenGenerator,
        );

        self::assertNull($handler(new GetJoinInvitationPreviewQuery($token, UserId::generate())));
    }

    private function family(): Family
    {
        return Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
    }
}

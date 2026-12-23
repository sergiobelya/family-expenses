<?php

namespace App\Tests\Unit\Application\Family\Query;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\InvitationId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Family\Application\Api\FamilyRateSettingsView;
use App\Family\Application\Api\GetFamilyRateSettingsQuery;
use App\Family\Application\Query\FamilyInvitationStatus;
use App\Family\Application\Query\FamilyInvitationView;
use App\Family\Application\Query\FamilyMemberView;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Application\Query\FamilySummaryView;
use App\Family\Application\Query\GetFamilyInvitationHandler;
use App\Family\Application\Query\GetFamilyInvitationQuery;
use App\Family\Application\Query\GetFamilyInvitationsHandler;
use App\Family\Application\Query\GetFamilyInvitationsQuery;
use App\Family\Application\Query\GetFamilyMembersHandler;
use App\Family\Application\Query\GetFamilyMembersQuery;
use App\Family\Application\Query\GetFamilyRateSettingsHandler;
use App\Family\Application\Query\GetFamilySettingsHandler;
use App\Family\Application\Query\GetFamilySettingsQuery;
use App\Family\Application\Query\GetUserFamiliesHandler;
use App\Family\Application\Query\GetUserFamiliesQuery;
use App\Family\Application\Query\GetUserFamilyCountHandler;
use App\Family\Application\Query\GetUserFamilyCountQuery;
use App\Family\Application\Query\GetUserFamilySummariesHandler;
use App\Family\Application\Query\GetUserFamilySummariesQuery;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Domain\ValueObject\FamilyExpenseWriteSettings;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Family\Domain\Repository\InvitationUseRepositoryInterface;
use PHPUnit\Framework\TestCase;

class FamilyQueryHandlersTest extends TestCase
{
    public function testGetFamilyMembers(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $member = FamilyMember::join($familyId, $userId);

        $repo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $repo->method('isMember')->with($familyId, $userId)->willReturn(true);
        $repo->method('findByFamilyId')->with($familyId)->willReturn([$member]);

        $handler = new GetFamilyMembersHandler($repo);
        $result = $handler(new GetFamilyMembersQuery($familyId, $userId));

        $this->assertEquals([FamilyMemberView::fromMember($member)], $result);
    }

    public function testGetFamilyMembersRejectsNonMember(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $repo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $repo->method('isMember')->with($familyId, $userId)->willReturn(false);
        $repo->expects(self::never())->method('findByFamilyId');

        $this->expectException(NotFamilyMemberException::class);
        (new GetFamilyMembersHandler($repo))(new GetFamilyMembersQuery($familyId, $userId));
    }

    public function testGetFamilyInvitations(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $invitations = [Invitation::create($familyId, $userId, 'hash', null, 1)];

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->with($familyId, $userId)->willReturn(true);

        $invRepo = $this->createMock(InvitationRepositoryInterface::class);
        $invRepo->method('findByFamilyId')->with($familyId)->willReturn($invitations);
        $usesRepo = $this->createMock(InvitationUseRepositoryInterface::class);
        $usesRepo->method('countByInvitationId')->with($familyId, $invitations[0]->getId())->willReturn(1);

        $handler = new GetFamilyInvitationsHandler($memberRepo, $invRepo, $usesRepo);
        $result = $handler(new GetFamilyInvitationsQuery($familyId, $userId));

        $this->assertInstanceOf(FamilyInvitationView::class, $result[0]);
        $this->assertSame($invitations[0]->getId(), $result[0]->invitationId);
        $this->assertSame(1, $result[0]->usesCount);
        $this->assertSame(FamilyInvitationStatus::FULLY_USED, $result[0]->status);
    }

    public function testGetFamilyInvitationsRejectsNonMember(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->with($familyId, $userId)->willReturn(false);
        $invRepo = $this->createMock(InvitationRepositoryInterface::class);
        $invRepo->expects(self::never())->method('findByFamilyId');
        $usesRepo = $this->createMock(InvitationUseRepositoryInterface::class);

        $this->expectException(NotFamilyMemberException::class);
        (new GetFamilyInvitationsHandler($memberRepo, $invRepo, $usesRepo))(
            new GetFamilyInvitationsQuery($familyId, $userId),
        );
    }

    public function testGetFamilySettings(): void
    {
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $userId = UserId::generate();

        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->method('findById')->with($family->getId())->willReturn($family);

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->with($family->getId(), $userId)->willReturn(true);

        $handler = new GetFamilySettingsHandler($familyRepo, $memberRepo);
        $result = $handler(new GetFamilySettingsQuery($family->getId(), $userId));

        $this->assertEquals(FamilySettingsView::fromFamily($family), $result);
    }

    public function testGetFamilySettingsRejectsNonMember(): void
    {
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $userId = UserId::generate();
        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->expects(self::never())->method('findById');
        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->with($family->getId(), $userId)->willReturn(false);

        $this->expectException(NotFamilyMemberException::class);
        (new GetFamilySettingsHandler($familyRepo, $memberRepo))(
            new GetFamilySettingsQuery($family->getId(), $userId),
        );
    }

    public function testGetFamilyRateSettingsReturnsOnlyTheCurrencySettings(): void
    {
        $family = Family::create(
            name: 'Smiths',
            timezone: Timezone::fromString('Europe/Warsaw'),
            defaultExpenseCurrency: CurrencyCode::fromString('PLN'),
            reportingCurrency: CurrencyCode::fromString('USD'),
            defaultExchangeRateProvider: ExchangeRateProvider::fromString('NBP'),
        );
        $userId = UserId::generate();
        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->expects(self::once())
            ->method('findExpenseWriteSettings')
            ->with($family->getId())
            ->willReturn(new FamilyExpenseWriteSettings(
                CurrencyCode::fromString('USD'),
                Timezone::fromString('Europe/Warsaw'),
                ExchangeRateProvider::fromString('NBP'),
            ));
        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->expects(self::once())->method('isMember')->with($family->getId(), $userId)->willReturn(true);

        $result = (new GetFamilyRateSettingsHandler($familyRepo, $memberRepo))(
            new GetFamilyRateSettingsQuery($family->getId(), $userId),
        );

        self::assertEquals(new FamilyRateSettingsView('USD', 'Europe/Warsaw', 'NBP'), $result);
    }

    public function testGetFamilyRateSettingsRejectsNonMemberBeforeReadingFamily(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->expects(self::never())->method('findExpenseWriteSettings');
        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->expects(self::once())->method('isMember')->with($familyId, $userId)->willReturn(false);

        $this->expectException(NotFamilyMemberException::class);
        (new GetFamilyRateSettingsHandler($familyRepo, $memberRepo))(
            new GetFamilyRateSettingsQuery($familyId, $userId),
        );
    }

    public function testGetFamilyInvitation(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $invitation = Invitation::create($familyId, $userId, 'hash', null, 2);

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->with($familyId, $userId)->willReturn(true);
        $invitationRepo = $this->createMock(InvitationRepositoryInterface::class);
        $invitationRepo->method('findById')->with($familyId, $invitation->getId())->willReturn($invitation);
        $usesRepo = $this->createMock(InvitationUseRepositoryInterface::class);
        $usesRepo->method('countByInvitationId')->with($familyId, $invitation->getId())->willReturn(0);

        $result = (new GetFamilyInvitationHandler($memberRepo, $invitationRepo, $usesRepo))(
            new GetFamilyInvitationQuery($familyId, $invitation->getId(), $userId),
        );

        $this->assertInstanceOf(FamilyInvitationView::class, $result);
        $this->assertSame(FamilyInvitationStatus::ACTIVE, $result->status);
    }

    public function testFamilyInvitationQueryRejectsNonMember(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->with($familyId, $userId)->willReturn(false);
        $invitationRepo = $this->createMock(InvitationRepositoryInterface::class);
        $invitationRepo->expects(self::never())->method('findById');
        $usesRepo = $this->createMock(InvitationUseRepositoryInterface::class);

        $this->expectException(NotFamilyMemberException::class);
        (new GetFamilyInvitationHandler($memberRepo, $invitationRepo, $usesRepo))(
            new GetFamilyInvitationQuery($familyId, InvitationId::generate(), $userId),
        );
    }

    public function testGetUserFamilyCount(): void
    {
        $userId = UserId::generate();
        $familyMemberRepository = $this->createMock(FamilyMemberRepositoryInterface::class);
        $familyMemberRepository->method('findByUserId')->with($userId)->willReturn([
            FamilyMember::join(FamilyId::generate(), $userId),
            FamilyMember::join(FamilyId::generate(), $userId),
        ]);

        self::assertSame(2, (new GetUserFamilyCountHandler($familyMemberRepository))(new GetUserFamilyCountQuery($userId)));
    }

    public function testGetUserFamilies(): void
    {
        $userId = UserId::generate();
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $member = FamilyMember::join($family->getId(), $userId);

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('findByUserId')->with($userId)->willReturn([$member]);

        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->method('findByIds')->with([$family->getId()])->willReturn([$family]);

        $handler = new GetUserFamiliesHandler($memberRepo, $familyRepo);
        $result = $handler(new GetUserFamiliesQuery($userId));

        $this->assertEquals([FamilySettingsView::fromFamily($family)], $result);
    }

    public function testGetUserFamilySummaries(): void
    {
        $userId = UserId::generate();
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $member = FamilyMember::join($family->getId(), $userId);
        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('findByUserId')->with($userId)->willReturn([$member]);
        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->method('findByIds')->with([$family->getId()])->willReturn([$family]);

        $result = (new GetUserFamilySummariesHandler($memberRepo, $familyRepo))(
            new GetUserFamilySummariesQuery($userId),
        );

        self::assertEquals([FamilySummaryView::fromFamily($family)], $result);
    }
}

<?php

namespace App\Tests\Unit\Application\Family\Command;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\CreateInvitationCommand;
use App\Family\Application\Command\CreateInvitationHandler;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Family\Application\Command\CreateInvitationResult;
use App\Family\Application\Command\RevokeInvitationCommand;
use App\Family\Application\Command\RevokeInvitationHandler;
use App\Family\Application\Command\UpdateFamilySettingsCommand;
use App\Family\Application\Command\UpdateFamilySettingsHandler;
use App\Family\Application\Security\InvitationTokenGeneratorInterface;
use App\Family\Application\Security\InvitationTokenHasher;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\Invitation;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use PHPUnit\Framework\TestCase;

class MoreFamilyCommandHandlersTest extends TestCase
{
    public function testCreateInvitationSuccess(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $rawToken = 'generated-invitation-token';

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->expects(self::once())->method('lockForMembershipMutation')->with($familyId)->willReturn(true);
        $memberRepo->expects($this->once())
            ->method('isMember')
            ->with($familyId, $userId)
            ->willReturn(true);

        $storedInvitation = null;
        $invitationRepo = $this->createMock(InvitationRepositoryInterface::class);
        $invitationRepo->expects($this->once())
            ->method('save')
            ->with(self::callback(static function (Invitation $invitation) use (&$storedInvitation): bool {
                $storedInvitation = $invitation;

                return true;
            }));

        $tokenGenerator = $this->createMock(InvitationTokenGeneratorInterface::class);
        $tokenGenerator->expects(self::once())->method('generateToken')->willReturn($rawToken);
        $tokenHasher = new InvitationTokenHasher();

        $handler = new CreateInvitationHandler(
            $familyRepo,
            $memberRepo,
            $invitationRepo,
            $tokenGenerator,
            $tokenHasher,
            $this->createMock(CommandExecutionStoreInterface::class),
        );
        $result = $handler(new CreateInvitationCommand($familyId, $userId, maxUses: 3));

        $this->assertInstanceOf(CreateInvitationResult::class, $result);
        $this->assertSame($rawToken, $result->rawToken);
        $this->assertInstanceOf(Invitation::class, $storedInvitation);
        $this->assertSame($tokenHasher->hash($rawToken), $storedInvitation->getTokenHash());
        $this->assertSame(3, $result->maxUses);
    }

    public function testCreateInvitationFailsIfNotMember(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->willReturn(false);
        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->expects(self::once())->method('lockForMembershipMutation')->with($familyId)->willReturn(true);

        $invitationRepo = $this->createMock(InvitationRepositoryInterface::class);
        $tokenGenerator = $this->createMock(InvitationTokenGeneratorInterface::class);
        $tokenGenerator->expects(self::never())->method('generateToken');

        $handler = new CreateInvitationHandler(
            $familyRepo,
            $memberRepo,
            $invitationRepo,
            $tokenGenerator,
            new InvitationTokenHasher(),
            $this->createMock(CommandExecutionStoreInterface::class),
        );

        $this->expectException(NotFamilyMemberException::class);
        $handler(new CreateInvitationCommand($familyId, $userId));
    }

    public function testRevokeInvitationSuccess(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $invitation = Invitation::create($familyId, $userId, 'hash123', null, 1);

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->willReturn(true);

        $invitationRepo = $this->createMock(InvitationRepositoryInterface::class);
        $invitationRepo->method('findById')->with($familyId, $invitation->getId())->willReturn($invitation);
        $invitationRepo->expects($this->once())->method('save')->with($invitation);

        $handler = new RevokeInvitationHandler($memberRepo, $invitationRepo);
        $handler(new RevokeInvitationCommand($familyId, $invitation->getId(), $userId));

        $this->assertTrue($invitation->isRevoked());
    }

    public function testUpdateFamilySettingsSuccess(): void
    {
        $family = Family::create('Old Name', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $userId = UserId::generate();

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->with($family->getId(), $userId)->willReturn(true);

        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->method('findById')->with($family->getId())->willReturn($family);
        $familyRepo->expects($this->once())->method('save')->with($family);

        $handler = new UpdateFamilySettingsHandler(
            $familyRepo,
            $memberRepo,
            $this->createMock(CommandExecutionStoreInterface::class),
        );
        $handler(new UpdateFamilySettingsCommand(
            familyId: $family->getId(),
            updatedByUserId: $userId,
            name: 'New Name',
            timezone: 'Europe/Warsaw',
            defaultExpenseCurrency: 'PLN',
            reportingCurrency: 'EUR',
            defaultExchangeRateProvider: 'nbp',
            countryCode: 'PL',
        ));

        $this->assertSame('New Name', (string) $family->getName());
        $this->assertSame('PL', (string) $family->getCountryCode());
        $this->assertSame('Europe/Warsaw', (string) $family->getTimezone());
        $this->assertSame('PLN', (string) $family->getDefaultExpenseCurrency());
        $this->assertSame('EUR', (string) $family->getReportingCurrency());
        $this->assertEquals(ExchangeRateProvider::fromString('NBP'), $family->getDefaultExchangeRateProvider());
    }

    public function testUpdateFamilySettingsCanClearDefaultExchangeRateProvider(): void
    {
        $family = Family::create(
            'Family',
            new Timezone('UTC'),
            new CurrencyCode('USD'),
            new CurrencyCode('EUR'),
            ExchangeRateProvider::fromString('NBP'),
        );
        $userId = UserId::generate();
        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->method('isMember')->with($family->getId(), $userId)->willReturn(true);
        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->method('findById')->with($family->getId())->willReturn($family);
        $familyRepo->expects(self::once())->method('save')->with($family);

        (new UpdateFamilySettingsHandler(
            $familyRepo,
            $memberRepo,
            $this->createMock(CommandExecutionStoreInterface::class),
        ))(
            new UpdateFamilySettingsCommand(
                familyId: $family->getId(),
                updatedByUserId: $userId,
                clearDefaultExchangeRateProvider: true,
            ),
        );

        self::assertNull($family->getDefaultExchangeRateProvider());
    }
}

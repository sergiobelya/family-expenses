<?php

namespace App\Tests\Unit\Application\Family\Query;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Api\ExpenseWriteSettingsView;
use App\Family\Application\Api\GetExpenseWriteSettingsQuery;
use App\Family\Application\Query\GetExpenseWriteSettingsHandler;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Domain\ValueObject\FamilyExpenseWriteSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GetExpenseWriteSettingsHandler::class)]
final class GetExpenseWriteSettingsHandlerTest extends TestCase
{
    public function testLocksFamilyThenChecksMembershipAndReturnsFreshSettings(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $familyRepository = $this->createMock(FamilyRepositoryInterface::class);
        $familyMembers = $this->createMock(FamilyMemberRepositoryInterface::class);
        $sequence = [];

        $familyRepository->expects(self::once())
            ->method('lockForExpenseWrite')
            ->with($familyId)
            ->willReturnCallback(static function () use (&$sequence): bool {
                $sequence[] = 'lock';

                return true;
            });
        $familyMembers->expects(self::once())
            ->method('isMember')
            ->with($familyId, $userId)
            ->willReturnCallback(static function () use (&$sequence): bool {
                $sequence[] = 'membership';

                return true;
            });
        $familyRepository->expects(self::once())
            ->method('findExpenseWriteSettings')
            ->with($familyId)
            ->willReturnCallback(static function () use (&$sequence): FamilyExpenseWriteSettings {
                $sequence[] = 'settings';

                return new FamilyExpenseWriteSettings(
                    CurrencyCode::fromString('EUR'),
                    Timezone::fromString('Europe/Warsaw'),
                    \App\Currency\Domain\ValueObject\ExchangeRateProvider::fromString('ECB'),
                );
            });

        $settings = (new GetExpenseWriteSettingsHandler($familyRepository, $familyMembers))(
            new GetExpenseWriteSettingsQuery($familyId, $userId),
        );

        self::assertSame(['lock', 'membership', 'settings'], $sequence);
        self::assertEquals(new ExpenseWriteSettingsView('EUR', 'Europe/Warsaw', 'ECB'), $settings);
    }

    public function testReturnsNullWithoutReadingSettingsWhenFamilyDoesNotExist(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $familyRepository = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepository->expects(self::once())->method('lockForExpenseWrite')->with($familyId)->willReturn(false);
        $familyRepository->expects(self::never())->method('findExpenseWriteSettings');
        $familyMembers = $this->createMock(FamilyMemberRepositoryInterface::class);
        $familyMembers->expects(self::never())->method('isMember');

        $settings = (new GetExpenseWriteSettingsHandler($familyRepository, $familyMembers))(
            new GetExpenseWriteSettingsQuery($familyId, $userId),
        );

        self::assertNull($settings);
    }

    public function testReturnsNullWithoutReadingSettingsWhenMembershipIsInactive(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $familyRepository = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepository->expects(self::once())->method('lockForExpenseWrite')->with($familyId)->willReturn(true);
        $familyRepository->expects(self::never())->method('findExpenseWriteSettings');
        $familyMembers = $this->createMock(FamilyMemberRepositoryInterface::class);
        $familyMembers->expects(self::once())->method('isMember')->with($familyId, $userId)->willReturn(false);

        $settings = (new GetExpenseWriteSettingsHandler($familyRepository, $familyMembers))(
            new GetExpenseWriteSettingsQuery($familyId, $userId),
        );

        self::assertNull($settings);
    }
}

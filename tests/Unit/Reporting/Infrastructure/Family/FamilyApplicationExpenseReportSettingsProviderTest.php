<?php

namespace App\Tests\Unit\Reporting\Infrastructure\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Api\FamilyRateSettingsView;
use App\Family\Application\Api\GetFamilyRateSettingsQuery;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Infrastructure\Family\FamilyApplicationExpenseReportSettingsProvider;
use PHPUnit\Framework\TestCase;

final class FamilyApplicationExpenseReportSettingsProviderTest extends TestCase
{
    public function testMapsFamilyApiSettingsIntoReportingSettings(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(new GetFamilyRateSettingsQuery($familyId, $userId))
            ->willReturn(new FamilyRateSettingsView('USD', 'Europe/Warsaw', 'NBP'));

        $result = (new FamilyApplicationExpenseReportSettingsProvider($dispatcher))->findForUser($familyId, $userId);

        self::assertEquals(
            new ExpenseReportFamilySettings(
                CurrencyCode::fromString('USD'),
                Timezone::fromString('Europe/Warsaw'),
                'NBP',
            ),
            $result,
        );
    }

    public function testReturnsNullWhenFamilySettingsAreUnavailable(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(new GetFamilyRateSettingsQuery($familyId, $userId))
            ->willReturn(null);

        self::assertNull((new FamilyApplicationExpenseReportSettingsProvider($dispatcher))->findForUser($familyId, $userId));
    }
}

<?php

namespace App\Tests\Unit\Expense\Infrastructure\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Family\ExpenseFamilyWriteSettings;
use App\Expense\Infrastructure\Family\FamilyApplicationExpenseFamilyWriteSettingsProvider;
use App\Family\Application\Api\ExpenseWriteSettingsView;
use App\Family\Application\Api\GetExpenseWriteSettingsQuery;
use PHPUnit\Framework\TestCase;

final class FamilyApplicationExpenseFamilyWriteSettingsProviderTest extends TestCase
{
    public function testMapsFamilyApiIntoExpenseOwnedSettings(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(new GetExpenseWriteSettingsQuery($familyId, $userId))
            ->willReturn(new ExpenseWriteSettingsView('USD', 'Europe/Warsaw', 'NBP'));

        $settings = (new FamilyApplicationExpenseFamilyWriteSettingsProvider($dispatcher))->findForUser(
            $familyId,
            $userId,
        );

        self::assertEquals(
            new ExpenseFamilyWriteSettings(
                CurrencyCode::fromString('USD'),
                Timezone::fromString('Europe/Warsaw'),
                'NBP',
            ),
            $settings,
        );
    }

    public function testMissingOrInactiveFamilyRemainsUnavailable(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(new GetExpenseWriteSettingsQuery($familyId, $userId))
            ->willReturn(null);

        self::assertNull(
            (new FamilyApplicationExpenseFamilyWriteSettingsProvider($dispatcher))->findForUser($familyId, $userId),
        );
    }
}

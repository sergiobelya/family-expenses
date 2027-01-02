<?php

namespace App\Expense\Infrastructure\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Family\ExpenseFamilyWriteSettings;
use App\Expense\Application\Family\ExpenseFamilyWriteSettingsProviderInterface;
use App\Family\Application\Api\ExpenseWriteSettingsView;
use App\Family\Application\Api\GetExpenseWriteSettingsQuery;
use LogicException;

final readonly class FamilyApplicationExpenseFamilyWriteSettingsProvider implements ExpenseFamilyWriteSettingsProviderInterface
{
    public function __construct(private MessageBusDispatcherInterface $messageBusDispatcher) {}

    #[\Override]
    public function findForUser(FamilyId $familyId, UserId $userId): ?ExpenseFamilyWriteSettings
    {
        $result = $this->messageBusDispatcher->dispatchQuery(new GetExpenseWriteSettingsQuery($familyId, $userId));
        if ($result === null) {
            return null;
        }
        if (!$result instanceof ExpenseWriteSettingsView) {
            throw new LogicException('Family expense write settings query returned an invalid result.');
        }

        return new ExpenseFamilyWriteSettings(
            reportingCurrency: CurrencyCode::fromString($result->reportingCurrency),
            timezone: Timezone::fromString($result->timezone),
            defaultExchangeRateProvider: $result->defaultExchangeRateProvider,
        );
    }
}

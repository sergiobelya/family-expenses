<?php

namespace App\Reporting\Infrastructure\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Api\FamilyRateSettingsView;
use App\Family\Application\Api\GetFamilyRateSettingsQuery;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use LogicException;

final readonly class FamilyApplicationExpenseReportSettingsProvider implements ExpenseReportFamilySettingsProviderInterface
{
    public function __construct(private MessageBusDispatcherInterface $messageBusDispatcher) {}

    #[\Override]
    public function findForUser(FamilyId $familyId, UserId $userId): ?ExpenseReportFamilySettings
    {
        $result = $this->messageBusDispatcher->dispatchQuery(new GetFamilyRateSettingsQuery($familyId, $userId));
        if ($result === null) {
            return null;
        }
        if (!$result instanceof FamilyRateSettingsView) {
            throw new LogicException('Family rate settings query returned an invalid result.');
        }

        return new ExpenseReportFamilySettings(
            CurrencyCode::fromString($result->reportingCurrency),
            Timezone::fromString($result->timezone),
            $result->defaultExchangeRateProvider,
        );
    }
}

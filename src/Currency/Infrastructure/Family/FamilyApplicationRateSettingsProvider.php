<?php

namespace App\Currency\Infrastructure\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Currency\Application\RateResolution\FamilyRateSettings;
use App\Currency\Application\RateResolution\FamilyRateSettingsProviderInterface;
use App\Family\Application\Api\FamilyRateSettingsView;
use App\Family\Application\Api\GetFamilyRateSettingsQuery;
use LogicException;

final readonly class FamilyApplicationRateSettingsProvider implements FamilyRateSettingsProviderInterface
{
    public function __construct(private MessageBusDispatcherInterface $messageBusDispatcher) {}

    #[\Override]
    public function findForUser(FamilyId $familyId, UserId $userId): ?FamilyRateSettings
    {
        $result = $this->messageBusDispatcher->dispatchQuery(new GetFamilyRateSettingsQuery($familyId, $userId));
        if ($result === null) {
            return null;
        }
        if (!$result instanceof FamilyRateSettingsView) {
            throw new LogicException('Family rate settings query returned an invalid result.');
        }

        return new FamilyRateSettings(
            reportingCurrency: CurrencyCode::fromString($result->reportingCurrency),
            timezone: Timezone::fromString($result->timezone),
            providerId: $result->defaultExchangeRateProvider,
        );
    }
}

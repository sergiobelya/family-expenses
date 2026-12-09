<?php

namespace App\Family\Application\Command;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Exception\FamilyNotFoundException;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Core\Domain\ValueObject\CountryCode;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
readonly class UpdateFamilySettingsHandler
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
    ) {}

    public function __invoke(UpdateFamilySettingsCommand $command): Family
    {
        $familyId = $command->familyId;
        $userId = $command->updatedByUserId;
        $family = $this->familyRepository->findById($familyId);
        if ($family === null) {
            throw FamilyNotFoundException::withId((string) $command->familyId);
        }

        if (!$this->familyMemberRepository->isMember($familyId, $userId)) {
            throw NotFamilyMemberException::forFamily((string) $command->familyId, (string) $command->updatedByUserId);
        }

        $family->updateSettings(
            name: $command->name ?? (string) $family->getName(),
            timezone: $command->timezone !== null ? Timezone::fromString($command->timezone) : $family->getTimezone(),
            defaultExpenseCurrency: $command->defaultExpenseCurrency !== null ? CurrencyCode::fromString($command->defaultExpenseCurrency) : $family->getDefaultExpenseCurrency(),
            reportingCurrency: $command->reportingCurrency !== null ? CurrencyCode::fromString($command->reportingCurrency) : $family->getReportingCurrency(),
            defaultExchangeRateProvider: $command->clearDefaultExchangeRateProvider
                ? null
                : ($command->defaultExchangeRateProvider !== null
                    ? ExchangeRateProvider::fromString($command->defaultExchangeRateProvider)
                    : $family->getDefaultExchangeRateProvider()),
            countryCode: $command->countryCode !== null ? CountryCode::fromString($command->countryCode) : $family->getCountryCode(),
            actorUserId: $userId,
        );

        $this->familyRepository->save($family);

        return $family;
    }
}

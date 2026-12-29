<?php

namespace App\Family\Application\Command;

use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Domain\Exception\FamilyNotFoundException;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Core\Domain\ValueObject\CountryCode;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use LogicException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
readonly class UpdateFamilySettingsHandler
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private CommandExecutionStoreInterface $executions,
    ) {}

    public function __invoke(UpdateFamilySettingsCommand $command): void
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

        if ($command->idempotencyKey !== null) {
            $start = $this->executions->start(
                $command->idempotencyKey,
                'family.settings.update',
                $this->requestPayload($command),
            );
            if (!$start->created) {
                if ($start->execution->status !== CommandExecutionStatus::SUCCEEDED) {
                    throw new LogicException('A completed family settings update has no successful result.');
                }

                return;
            }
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
        if ($command->idempotencyKey !== null) {
            $this->executions->succeed($command->idempotencyKey, []);
        }
    }

    /** @return array<string, mixed> */
    private function requestPayload(UpdateFamilySettingsCommand $command): array
    {
        return [
            'family_id' => (string) $command->familyId,
            'updated_by_user_id' => (string) $command->updatedByUserId,
            'name' => $command->name,
            'timezone' => $command->timezone,
            'default_expense_currency' => $command->defaultExpenseCurrency,
            'reporting_currency' => $command->reportingCurrency,
            'default_exchange_rate_provider' => $command->defaultExchangeRateProvider,
            'clear_default_exchange_rate_provider' => $command->clearDefaultExchangeRateProvider,
            'country_code' => $command->countryCode,
        ];
    }
}

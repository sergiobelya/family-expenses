<?php

namespace App\Family\Application\Command;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Core\Domain\ValueObject\CountryCode;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use LogicException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateFamilyHandler
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private CommandExecutionStoreInterface $executions,
    ) {}

    public function __invoke(CreateFamilyCommand $command): CreateFamilyResult
    {
        if ($command->idempotencyKey === null) {
            return $this->createFamily($command);
        }

        $start = $this->executions->start(
            $command->idempotencyKey,
            'family.create',
            $this->requestPayload($command),
        );
        if (!$start->created) {
            return $this->resultFromExecution($start->execution);
        }

        $result = $this->createFamily($command);
        $this->executions->succeed($command->idempotencyKey, [
            'family_id' => (string) $result->familyId,
            'family_name' => $result->familyName,
        ]);

        return $result;
    }

    private function createFamily(CreateFamilyCommand $command): CreateFamilyResult
    {
        $family = Family::create(
            name: $command->name,
            timezone: Timezone::fromString($command->timezone),
            defaultExpenseCurrency: CurrencyCode::fromString($command->defaultExpenseCurrency),
            reportingCurrency: CurrencyCode::fromString($command->reportingCurrency),
            defaultExchangeRateProvider: $command->defaultExchangeRateProvider !== null
                ? ExchangeRateProvider::fromString($command->defaultExchangeRateProvider)
                : null,
            countryCode: $command->countryCode !== null ? CountryCode::fromString($command->countryCode) : null,
            creatorUserId: $command->userId,
        );
        $this->familyRepository->save($family);

        $member = FamilyMember::join(
            familyId: $family->getId(),
            userId: $command->userId,
        );
        $this->familyMemberRepository->save($member);

        return new CreateFamilyResult($family->getId(), (string) $family->getName());
    }

    /** @return array<string, mixed> */
    private function requestPayload(CreateFamilyCommand $command): array
    {
        return [
            'user_id' => (string) $command->userId,
            'name' => $command->name,
            'timezone' => $command->timezone,
            'default_expense_currency' => $command->defaultExpenseCurrency,
            'reporting_currency' => $command->reportingCurrency,
            'default_exchange_rate_provider' => $command->defaultExchangeRateProvider,
            'country_code' => $command->countryCode,
        ];
    }

    private function resultFromExecution(CommandExecution $execution): CreateFamilyResult
    {
        $outcome = $execution->outcomePayload;
        $familyId = $outcome['family_id'] ?? null;
        $familyName = $outcome['family_name'] ?? null;
        if (
            $execution->status !== CommandExecutionStatus::SUCCEEDED
            || !is_string($familyId)
            || !is_string($familyName)
        ) {
            throw new LogicException('A completed family creation has no successful result.');
        }

        return new CreateFamilyResult(
            \App\Core\Domain\ValueObject\FamilyId::fromString($familyId),
            $familyName,
        );
    }
}

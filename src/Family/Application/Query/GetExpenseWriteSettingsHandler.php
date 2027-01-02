<?php

namespace App\Family\Application\Query;

use App\Family\Application\Api\ExpenseWriteSettingsView;
use App\Family\Application\Api\GetExpenseWriteSettingsQuery;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetExpenseWriteSettingsHandler
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
    ) {}

    public function __invoke(GetExpenseWriteSettingsQuery $query): ?ExpenseWriteSettingsView
    {
        if (!$this->familyRepository->lockForExpenseWrite($query->familyId)) {
            return null;
        }

        if (!$this->familyMemberRepository->isMember($query->familyId, $query->requestedByUserId)) {
            return null;
        }

        $settings = $this->familyRepository->findExpenseWriteSettings($query->familyId);
        if ($settings === null) {
            return null;
        }

        return new ExpenseWriteSettingsView(
            reportingCurrency: (string) $settings->reportingCurrency,
            timezone: (string) $settings->timezone,
            defaultExchangeRateProvider: $settings->exchangeRateProvider?->id,
        );
    }
}

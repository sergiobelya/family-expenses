<?php

namespace App\Family\Application\Query;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Application\Api\FamilyRateSettingsView;
use App\Family\Application\Api\GetFamilyRateSettingsQuery;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetFamilyRateSettingsHandler
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
    ) {}

    public function __invoke(GetFamilyRateSettingsQuery $query): ?FamilyRateSettingsView
    {
        if (!$this->familyMemberRepository->isMember($query->familyId, $query->requestedByUserId)) {
            throw NotFamilyMemberException::forFamily((string) $query->familyId, (string) $query->requestedByUserId);
        }

        $settings = $this->familyRepository->findExpenseWriteSettings($query->familyId);
        if ($settings === null) {
            return null;
        }

        return new FamilyRateSettingsView(
            reportingCurrency: (string) $settings->reportingCurrency,
            timezone: (string) $settings->timezone,
            defaultExchangeRateProvider: $settings->exchangeRateProvider?->id,
        );
    }
}

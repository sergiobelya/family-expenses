<?php

namespace App\Reporting\Application\Query;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Reporting\Application\Exception\InvalidExpenseReportPeriodException;
use App\Reporting\Application\Projection\ExpenseReportRateRequirement;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetExpenseReportRateRequirementsHandler
{
    public function __construct(
        private ExpenseReportReadRepositoryInterface $readRepository,
        private FamilyMembershipInterface $familyMembership,
    ) {}

    public function __invoke(GetExpenseReportRateRequirementsQuery $query): ExpenseReportRateRequirements
    {
        if (!$this->familyMembership->isMember($query->familyId, $query->requestedByUserId)) {
            throw NotFamilyMemberException::forFamily(
                (string) $query->familyId,
                (string) $query->requestedByUserId,
            );
        }
        if ($query->periodStart->format('Y-m-d') > $query->periodEnd->format('Y-m-d')) {
            throw new InvalidExpenseReportPeriodException();
        }

        $counts = [];
        $expenseCount = 0;
        foreach ($this->readRepository->findExpenses(
            $query->familyId,
            $query->reportingCurrency,
            $query->periodStart,
            $query->periodEnd,
        ) as $expense) {
            ++$expenseCount;
            if ($expense->currency->equals($query->reportingCurrency) || $expense->appliedConversion !== null) {
                continue;
            }
            $currency = (string) $expense->currency;
            $counts[$currency] = ($counts[$currency] ?? 0) + 1;
        }
        ksort($counts);

        $requirements = [];
        foreach ($counts as $currency => $count) {
            $requirements[] = new ExpenseReportRateRequirement(CurrencyCode::fromString($currency), $count);
        }

        return new ExpenseReportRateRequirements($expenseCount, $requirements);
    }
}

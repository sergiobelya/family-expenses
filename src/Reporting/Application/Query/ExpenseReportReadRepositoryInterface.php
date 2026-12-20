<?php

namespace App\Reporting\Application\Query;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use DateTimeImmutable;

interface ExpenseReportReadRepositoryInterface
{
    /**
     * @return list<ExpenseReportReadExpense>
     */
    public function findExpenses(
        FamilyId $familyId,
        CurrencyCode $reportingCurrency,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
    ): array;
}

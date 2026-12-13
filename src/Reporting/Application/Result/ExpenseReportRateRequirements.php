<?php

namespace App\Reporting\Application\Result;

use App\Reporting\Application\Projection\ExpenseReportRateRequirement;

final readonly class ExpenseReportRateRequirements
{
    /**
     * @param list<ExpenseReportRateRequirement> $requirements
     */
    public function __construct(
        public int $expenseCount,
        public array $requirements,
    ) {}
}

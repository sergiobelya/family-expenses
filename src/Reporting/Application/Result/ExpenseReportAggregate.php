<?php

namespace App\Reporting\Application\Result;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;

final readonly class ExpenseReportAggregate
{
    /**
     * @param list<ExpenseReportRow> $rows
     * @param list<ExpenseReportRateDetail> $rateDetails
     */
    public function __construct(
        public string $periodStart,
        public string $periodEnd,
        public CurrencyCode $reportingCurrency,
        public ReportTimeGrouping $timeGrouping,
        public bool $groupByStore,
        public bool $groupByCategory,
        public MoneyAmount $convertedSubtotal,
        public int $expenseCount,
        public int $unconvertedExpenseCount,
        public array $rows,
        public array $rateDetails,
    ) {}

    public function isComplete(): bool
    {
        return $this->unconvertedExpenseCount === 0;
    }
}

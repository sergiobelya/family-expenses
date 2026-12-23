<?php

namespace App\Reporting\Domain\ValueObject;

use App\Core\Domain\ValueObject\CurrencyCode;

final readonly class ExpenseReportCalculationSettings
{
    public function __construct(
        public ExpenseReportPeriod $period,
        public CurrencyCode $reportingCurrency,
        public ReportTimeGrouping $timeGrouping,
        public bool $groupByStore,
        public bool $groupByCategory,
    ) {}

    public function equals(self $other): bool
    {
        return $this->period->equals($other->period)
            && $this->reportingCurrency->equals($other->reportingCurrency)
            && $this->timeGrouping === $other->timeGrouping
            && $this->groupByStore === $other->groupByStore
            && $this->groupByCategory === $other->groupByCategory;
    }
}

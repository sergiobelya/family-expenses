<?php

namespace App\Reporting\Domain\ValueObject;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;

final readonly class ExpenseReportSettings
{
    public function __construct(
        public ExpenseReportPeriod $period,
        public CurrencyCode $reportingCurrency,
        public Timezone $timezone,
        public ?string $rateProviderId,
        public ReportTimeGrouping $timeGrouping,
        public bool $groupByStore,
        public bool $groupByCategory,
    ) {
        if (
            $rateProviderId !== null
            && (trim($rateProviderId) === '' || strlen($rateProviderId) > 100)
        ) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_PROVIDER_ID);
        }
    }

    public function equals(self $other): bool
    {
        return $this->period->equals($other->period)
            && $this->reportingCurrency->equals($other->reportingCurrency)
            && $this->timezone->equals($other->timezone)
            && $this->rateProviderId === $other->rateProviderId
            && $this->timeGrouping === $other->timeGrouping
            && $this->groupByStore === $other->groupByStore
            && $this->groupByCategory === $other->groupByCategory;
    }

    public function calculationSettings(): ExpenseReportCalculationSettings
    {
        return new ExpenseReportCalculationSettings(
            $this->period,
            $this->reportingCurrency,
            $this->timeGrouping,
            $this->groupByStore,
            $this->groupByCategory,
        );
    }
}

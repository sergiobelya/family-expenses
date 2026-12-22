<?php

namespace App\Reporting\Domain\Calculation;

use App\Core\Domain\ValueObject\MoneyAmount;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\ValueObject\ExpenseReportCalculationSettings;

final readonly class ExpenseReportCalculationResult
{
    /**
     * @param list<ExpenseReportCalculationRow> $rows
     * @param list<ExpenseReportCalculationRateDetail> $rateDetails
     */
    public function __construct(
        public ExpenseReportCalculationSettings $settings,
        public MoneyAmount $convertedSubtotal,
        public int $expenseCount,
        public int $unconvertedExpenseCount,
        public array $rows,
        public array $rateDetails,
    ) {
        if (
            !$convertedSubtotal->getCurrency()->equals($settings->reportingCurrency)
            || $expenseCount < 0
            || $unconvertedExpenseCount < 0
            || $unconvertedExpenseCount > $expenseCount
        ) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RESULT);
        }

        foreach ($rows as $row) {
            if (!$row->amount->getCurrency()->equals($settings->reportingCurrency)) {
                throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RESULT);
            }
        }
        foreach ($rateDetails as $detail) {
            if (!$detail->targetCurrency->equals($settings->reportingCurrency)) {
                throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RESULT);
            }
        }
    }

    public function isComplete(): bool
    {
        return $this->unconvertedExpenseCount === 0;
    }
}

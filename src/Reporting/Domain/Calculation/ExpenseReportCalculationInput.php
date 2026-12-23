<?php

namespace App\Reporting\Domain\Calculation;

use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\ValueObject\ExpenseReportCalculationSettings;

final readonly class ExpenseReportCalculationInput
{
    /**
     * @param list<ExpenseReportCalculationExpense> $expenses
     */
    public function __construct(
        public ExpenseReportCalculationSettings $settings,
        public array $expenses,
    ) {
        foreach ($expenses as $expense) {
            if (!$settings->period->contains($expense->purchaseDate)) {
                throw new InvalidExpenseReportException(ExpenseReportError::INVALID_EXPENSE_DATA);
            }
        }
    }
}

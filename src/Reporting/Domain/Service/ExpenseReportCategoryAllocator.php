<?php

namespace App\Reporting\Domain\Service;

use App\Reporting\Domain\Calculation\ExpenseReportCalculationExpense;
use App\Reporting\Domain\Calculation\ExpenseReportCategoryShare;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;

final readonly class ExpenseReportCategoryAllocator
{
    /**
     * @param numeric-string $convertedAmount
     * @return list<ExpenseReportCategoryShare>
     */
    public function allocate(ExpenseReportCalculationExpense $expense, string $convertedAmount): array
    {
        $this->assertAllocationsReconcile($expense);
        $shares = $this->initialShares($expense, $convertedAmount);
        $remainder = $this->remainingMinorUnits($convertedAmount, $shares);
        if ($remainder < 0 || $remainder > count($shares)) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_ALLOCATION);
        }

        usort($shares, $this->compareRemainders(...));

        return $this->distributeRemainder($shares, $remainder);
    }

    private function assertAllocationsReconcile(ExpenseReportCalculationExpense $expense): void
    {
        /** @var numeric-string $total */
        $total = '0';
        foreach ($expense->allocations as $allocation) {
            $total = bcadd($total, $allocation->amount->getMinorUnits(), 0);
        }
        if (bccomp($total, $expense->amount->getMinorUnits(), 0) !== 0) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_ALLOCATION);
        }
    }

    /**
     * @param numeric-string $convertedAmount
     * @return list<ExpenseReportCategoryShare>
     */
    private function initialShares(ExpenseReportCalculationExpense $expense, string $convertedAmount): array
    {
        $shares = [];
        foreach ($expense->allocations as $allocation) {
            $numerator = bcmul($convertedAmount, $allocation->amount->getMinorUnits(), 0);
            $shares[] = new ExpenseReportCategoryShare(
                $allocation->categoryId,
                $allocation->categoryName,
                bcdiv($numerator, $expense->amount->getMinorUnits(), 0),
                bcmod($numerator, $expense->amount->getMinorUnits(), 0),
            );
        }

        return $shares;
    }

    /**
     * @param numeric-string $convertedAmount
     * @param list<ExpenseReportCategoryShare> $shares
     */
    private function remainingMinorUnits(string $convertedAmount, array $shares): int
    {
        /** @var numeric-string $roundedTotal */
        $roundedTotal = '0';
        foreach ($shares as $share) {
            $roundedTotal = bcadd($roundedTotal, $share->amountMinorUnits, 0);
        }

        return (int) bcsub($convertedAmount, $roundedTotal, 0);
    }

    private function compareRemainders(ExpenseReportCategoryShare $left, ExpenseReportCategoryShare $right): int
    {
        $remainderOrder = bccomp($right->remainder ?? '0', $left->remainder ?? '0', 0);
        if ($remainderOrder !== 0) {
            return $remainderOrder;
        }

        return strcmp((string) $left->categoryId, (string) $right->categoryId);
    }

    /**
     * @param list<ExpenseReportCategoryShare> $shares
     * @return list<ExpenseReportCategoryShare>
     */
    private function distributeRemainder(array $shares, int $remainder): array
    {
        $result = [];
        foreach ($shares as $index => $share) {
            $amount = $share->amountMinorUnits;
            if ($index < $remainder) {
                $amount = bcadd($amount, '1', 0);
            }
            $result[] = $share->withAmount($amount);
        }

        return $result;
    }
}

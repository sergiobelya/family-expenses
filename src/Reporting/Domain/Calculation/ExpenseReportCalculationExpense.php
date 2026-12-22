<?php

namespace App\Reporting\Domain\Calculation;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ExpenseReportCalculationExpense
{
    /**
     * @param list<ExpenseReportCalculationAllocation> $allocations
     */
    public function __construct(
        public ExpenseId $expenseId,
        public string $purchaseDate,
        public StoreId $storeId,
        public string $storeName,
        public MoneyAmount $amount,
        public array $allocations,
        public ?ExpenseReportAppliedConversion $appliedConversion,
    ) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $purchaseDate, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $purchaseDate) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_EXPENSE_DATA);
        }

        foreach ($allocations as $allocation) {
            if (!$allocation->amount->getCurrency()->equals($amount->getCurrency())) {
                throw new InvalidExpenseReportException(ExpenseReportError::INVALID_ALLOCATION);
            }
        }
    }
}

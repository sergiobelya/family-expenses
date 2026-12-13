<?php

namespace App\Reporting\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Application\Projection\ExpenseReportAllocation;
use App\Reporting\Application\Projection\ExpenseReportAppliedConversion;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;

final class ExpenseReportReadExpenseBuilder
{
    /** @var list<ExpenseReportAllocation> */
    private array $allocations = [];

    /**
     * @param numeric-string $amountMinorUnits
     */
    public function __construct(
        private readonly ExpenseId $expenseId,
        private readonly string $purchaseDate,
        private readonly StoreId $storeId,
        private readonly string $storeName,
        private readonly string $amountMinorUnits,
        private readonly CurrencyCode $currency,
        private readonly ?ExpenseReportAppliedConversion $appliedConversion,
    ) {}

    public function addAllocation(ExpenseReportAllocation $allocation): void
    {
        $this->allocations[] = $allocation;
    }

    public function build(): ExpenseReportReadExpense
    {
        return new ExpenseReportReadExpense(
            $this->expenseId,
            $this->purchaseDate,
            $this->storeId,
            $this->storeName,
            $this->amountMinorUnits,
            $this->currency,
            $this->allocations,
            $this->appliedConversion,
        );
    }
}

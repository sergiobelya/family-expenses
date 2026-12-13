<?php

namespace App\Reporting\Application\Projection;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;

final readonly class ExpenseReportReadExpense
{
    /**
     * @param numeric-string $amountMinorUnits
     * @param list<ExpenseReportAllocation> $allocations
     */
    public function __construct(
        public ExpenseId $expenseId,
        public string $purchaseDate,
        public StoreId $storeId,
        public string $storeName,
        public string $amountMinorUnits,
        public CurrencyCode $currency,
        public array $allocations,
        public ?ExpenseReportAppliedConversion $appliedConversion,
    ) {}
}

<?php

namespace App\Expense\Application\Result;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use DateTimeImmutable;

final readonly class ExpenseHistoryItem
{
    /**
     * @param list<ExpenseAllocationView> $allocations
     */
    public function __construct(
        public ExpenseId $expenseId,
        public StoreId $storeId,
        public string $storeName,
        public string $amount,
        public string $currency,
        public DateTimeImmutable $purchaseDate,
        public array $allocations,
    ) {}
}

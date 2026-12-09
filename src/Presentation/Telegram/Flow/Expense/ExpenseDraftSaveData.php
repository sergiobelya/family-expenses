<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\StoreId;
use DateTimeImmutable;

final readonly class ExpenseDraftSaveData
{
    /**
     * @param list<\App\Expense\Domain\Allocation\DTO\ExpenseAllocationData> $categoryAllocations
     */
    public function __construct(
        public StoreId $storeId,
        public string $amount,
        public string $currency,
        public DateTimeImmutable $purchaseDate,
        public array $categoryAllocations,
    ) {}
}

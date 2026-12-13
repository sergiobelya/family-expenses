<?php

namespace App\Expense\Application\Result;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;

final readonly class ExpenseDetails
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
        public UserId $authorUserId,
        public bool $isAuthor,
        public array $allocations,
        public ?ExpenseConversionView $conversion = null,
        public int $version = 1,
    ) {}
}

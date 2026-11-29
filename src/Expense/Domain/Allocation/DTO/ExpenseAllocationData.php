<?php

namespace App\Expense\Domain\Allocation\DTO;

use App\Core\Domain\ValueObject\CategoryId;

final readonly class ExpenseAllocationData
{
    public function __construct(
        public CategoryId $categoryId,
        public string $amount,
    ) {
    }
}

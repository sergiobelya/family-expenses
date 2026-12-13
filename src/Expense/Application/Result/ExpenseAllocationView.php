<?php

namespace App\Expense\Application\Result;

use App\Core\Domain\ValueObject\CategoryId;

final readonly class ExpenseAllocationView
{
    public function __construct(
        public CategoryId $categoryId,
        public string $categoryName,
        public string $amount,
    ) {}
}

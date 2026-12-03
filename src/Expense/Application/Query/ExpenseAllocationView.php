<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\CategoryId;

final readonly class ExpenseAllocationView
{
    public function __construct(
        public CategoryId $categoryId,
        public string $categoryName,
        public string $amount,
    ) {}
}

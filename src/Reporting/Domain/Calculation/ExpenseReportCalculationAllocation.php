<?php

namespace App\Reporting\Domain\Calculation;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\MoneyAmount;

final readonly class ExpenseReportCalculationAllocation
{
    public function __construct(
        public CategoryId $categoryId,
        public string $categoryName,
        public MoneyAmount $amount,
    ) {}
}

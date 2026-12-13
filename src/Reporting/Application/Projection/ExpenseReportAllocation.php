<?php

namespace App\Reporting\Application\Projection;

use App\Core\Domain\ValueObject\CategoryId;

final readonly class ExpenseReportAllocation
{
    /**
     * @param numeric-string $amountMinorUnits
     */
    public function __construct(
        public CategoryId $categoryId,
        public string $categoryName,
        public string $amountMinorUnits,
    ) {}
}

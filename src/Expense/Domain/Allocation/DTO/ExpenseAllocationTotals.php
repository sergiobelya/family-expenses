<?php

namespace App\Expense\Domain\Allocation\DTO;

final readonly class ExpenseAllocationTotals
{
    /**
     * @param numeric-string $total
     * @param numeric-string $allocated
     * @param numeric-string $remaining
     * @param numeric-string $excess
     */
    public function __construct(
        public string $total,
        public string $allocated,
        public string $remaining,
        public int $precision,
        public string $excess,
    ) {
    }
}

<?php

namespace App\Presentation\Telegram\Flow\Expense;

final readonly class ExpenseCategoryAllocationView
{
    public function __construct(
        public string $categoryName,
        public string $amount,
    ) {
    }
}

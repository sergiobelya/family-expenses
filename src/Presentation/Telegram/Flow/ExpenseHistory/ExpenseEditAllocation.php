<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CategoryId;

final readonly class ExpenseEditAllocation
{
    public function __construct(
        public ?CategoryId $categoryId,
        public ?string $categoryName,
        public ?string $amount,
    ) {}
}

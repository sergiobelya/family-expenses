<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\ExpenseId;

final readonly class ExpenseHistoryCallback
{
    public function __construct(
        public ExpenseHistoryAction $action,
        public ?string $cursor = null,
        public ?ExpenseId $expenseId = null,
        public ?string $value = null,
        public ?int $page = null,
    ) {}
}

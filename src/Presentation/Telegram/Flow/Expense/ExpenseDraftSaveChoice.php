<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\ExpenseConversionSnapshot;

final readonly class ExpenseDraftSaveChoice
{
    public function __construct(
        public ?ExpenseConversionSnapshot $conversion,
        public ?string $requestedProvider,
        public bool $saveWithoutConversion,
    ) {}
}

<?php

namespace App\Expense\Application\Draft;

use App\Expense\Application\ExpenseConversionSnapshot;

final readonly class ExpenseDraftSaveDecision
{
    public function __construct(
        public ?ExpenseConversionSnapshot $conversion,
        public ?string $requestedProvider,
        public bool $saveWithoutConversion,
    ) {}
}

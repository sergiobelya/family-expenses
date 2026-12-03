<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

final readonly class ExpenseHistoryAmountRange
{
    /**
     * @param numeric-string $fromMinorUnits
     * @param numeric-string $toMinorUnits
     */
    public function __construct(
        public string $fromMinorUnits,
        public string $toMinorUnits,
    ) {}
}

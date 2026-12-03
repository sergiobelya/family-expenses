<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

final readonly class ExpenseHistoryDateRangeResult
{
    private function __construct(
        public ?ExpenseHistoryDateRange $range,
        public ?string $errorKey,
    ) {}

    public static function success(ExpenseHistoryDateRange $range): self
    {
        return new self($range, null);
    }

    public static function failure(string $errorKey): self
    {
        return new self(null, $errorKey);
    }
}

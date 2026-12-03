<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use DateTimeImmutable;

final readonly class ExpenseHistoryDateRange
{
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {}
}

<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class ExpenseReportPeriod
{
    public function __construct(
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
    ) {
        if ($start->format('Y-m-d') > $end->format('Y-m-d')) {
            throw new InvalidArgumentException('Report period start must not be after its end.');
        }
    }
}

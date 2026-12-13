<?php

namespace App\Reporting\Application\Query;

final readonly class ExpenseReportTimeBucket
{
    public function __construct(
        public string $key,
        public ?string $startDate,
        public ?string $endDate,
    ) {}
}

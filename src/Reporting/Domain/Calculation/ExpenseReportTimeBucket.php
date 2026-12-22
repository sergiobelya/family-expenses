<?php

namespace App\Reporting\Domain\Calculation;

final readonly class ExpenseReportTimeBucket
{
    public function __construct(
        public string $key,
        public ?string $startDate,
        public ?string $endDate,
    ) {}
}

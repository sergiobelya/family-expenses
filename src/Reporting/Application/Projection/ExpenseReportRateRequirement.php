<?php

namespace App\Reporting\Application\Projection;

use App\Core\Domain\ValueObject\CurrencyCode;
use InvalidArgumentException;

final readonly class ExpenseReportRateRequirement
{
    public function __construct(
        public CurrencyCode $sourceCurrency,
        public int $expenseCount,
    ) {
        if ($expenseCount < 1) {
            throw new InvalidArgumentException('A report rate requirement must include at least one expense.');
        }
    }
}

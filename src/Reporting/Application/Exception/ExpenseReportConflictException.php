<?php

namespace App\Reporting\Application\Exception;

use RuntimeException;

final class ExpenseReportConflictException extends RuntimeException
{
    public static function changed(): self
    {
        return new self('Expense report changed concurrently.');
    }
}

<?php

namespace App\Reporting\Application\Session;

use RuntimeException;

final class ExpenseReportSessionConflictException extends RuntimeException
{
    public static function changed(): self
    {
        return new self('Expense report session changed concurrently.');
    }
}

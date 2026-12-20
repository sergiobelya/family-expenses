<?php

namespace App\Reporting\Application\Session;

use RuntimeException;

final class ExpenseReportSessionNotFoundException extends RuntimeException
{
    public static function expired(): self
    {
        return new self('Expense report session was not found or has expired.');
    }
}

<?php

namespace App\Reporting\Application\Exception;

use RuntimeException;

final class ExpenseReportNotFoundException extends RuntimeException
{
    public static function notFound(): self
    {
        return new self('Expense report was not found.');
    }
}

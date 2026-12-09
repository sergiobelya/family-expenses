<?php

namespace App\Expense\Domain\Exception;

use InvalidArgumentException;

final class InvalidExpenseConversionException extends InvalidArgumentException
{
    public function __construct(public readonly ExpenseConversionValidationError $reason)
    {
        parent::__construct('Invalid expense conversion: ' . $this->reason->value);
    }
}

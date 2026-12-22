<?php

namespace App\Reporting\Domain\Exception;

use DomainException;

final class InvalidExpenseReportException extends DomainException
{
    public function __construct(public readonly ExpenseReportError $reason)
    {
        parent::__construct('Invalid expense report: ' . $this->reason->value);
    }
}

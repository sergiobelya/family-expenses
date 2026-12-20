<?php

namespace App\Reporting\Application\Exception;

use DomainException;

final class InvalidExpenseReportPeriodException extends DomainException
{
    public function __construct()
    {
        parent::__construct('The expense report period start must not be after its end.');
    }
}

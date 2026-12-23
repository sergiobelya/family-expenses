<?php

namespace App\Reporting\Domain\ValueObject;

enum ExpenseReportRateType: string
{
    case AUTOMATIC = 'automatic';
    case MANUAL = 'manual';
}

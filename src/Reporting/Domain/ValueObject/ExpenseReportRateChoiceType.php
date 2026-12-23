<?php

namespace App\Reporting\Domain\ValueObject;

enum ExpenseReportRateChoiceType: string
{
    case AUTOMATIC = 'automatic';
    case MANUAL = 'manual';
    case UNCONVERTED = 'unconverted';
}

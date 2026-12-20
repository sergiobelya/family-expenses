<?php

namespace App\Reporting\Application\Session;

enum ExpenseReportRateChoiceType: string
{
    case AUTOMATIC = 'automatic';
    case MANUAL = 'manual';
    case UNCONVERTED = 'unconverted';
}

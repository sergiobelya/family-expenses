<?php

namespace App\Reporting\Application\Session;

enum ExpenseReportGenerationStage: string
{
    case CHECKING_RATES = 'checking_rates';
    case GENERATING = 'generating';
}

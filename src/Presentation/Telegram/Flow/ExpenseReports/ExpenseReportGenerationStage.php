<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

enum ExpenseReportGenerationStage: string
{
    case CHECKING_RATES = 'checking_rates';
    case GENERATING = 'generating';
}

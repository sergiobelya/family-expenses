<?php

namespace App\Reporting\Application\Service;

use App\Reporting\Application\Session\ExpenseReportSession;

interface ExpenseReportGenerationProgressPublisherInterface
{
    public function generationStarted(ExpenseReportSession $session): void;
}

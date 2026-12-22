<?php

namespace App\Reporting\Application\Service;

use App\Reporting\Application\Message\ExpenseReportProcessingOutcome;
use App\Reporting\Domain\Entity\ExpenseReportGenerationSnapshot;

interface ExpenseReportGenerationProcessorInterface
{
    public function generate(ExpenseReportGenerationSnapshot $snapshot): ExpenseReportProcessingOutcome;
}

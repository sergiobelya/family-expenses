<?php

namespace App\Reporting\Application\Service;

use App\Reporting\Domain\Entity\ExpenseReportGenerationSnapshot;

interface ExpenseReportGenerationProgressPublisherInterface
{
    public function generationStarted(ExpenseReportGenerationSnapshot $snapshot): void;
}

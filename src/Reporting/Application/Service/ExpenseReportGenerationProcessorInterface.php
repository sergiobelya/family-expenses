<?php

namespace App\Reporting\Application\Service;

use App\Core\Domain\ValueObject\Timezone;
use App\Reporting\Application\Session\ExpenseReportGenerationOutcome;
use App\Reporting\Application\Session\ExpenseReportSession;

interface ExpenseReportGenerationProcessorInterface
{
    public function generate(
        ExpenseReportSession $session,
        ?string $providerId,
        Timezone $timezone,
    ): ExpenseReportGenerationOutcome;
}

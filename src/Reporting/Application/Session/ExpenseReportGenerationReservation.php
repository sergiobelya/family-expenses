<?php

namespace App\Reporting\Application\Session;

final readonly class ExpenseReportGenerationReservation
{
    public function __construct(
        public ExpenseReportSession $session,
        public bool $requiresEnqueue,
        public bool $shouldShowProgress,
    ) {}
}

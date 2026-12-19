<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Reporting\Application\Session\ExpenseReportSession;

interface ExpenseReportOutcomeDeliveryInterface
{
    public function deliverPendingForChat(int $chatId): bool;

    public function deliverCurrent(ExpenseReportSession $session): bool;
}

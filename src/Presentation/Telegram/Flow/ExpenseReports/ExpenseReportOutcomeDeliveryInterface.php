<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface ExpenseReportOutcomeDeliveryInterface
{
    public function deliverPendingForUser(TelegramFamilyMemberContext $context): bool;

    public function deliverCurrent(ExpenseReportSession $session): bool;
}

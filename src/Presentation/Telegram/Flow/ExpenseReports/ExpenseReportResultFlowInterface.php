<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface ExpenseReportResultFlowInterface
{
    public function renderCurrent(
        ExpenseReportSession $session,
        ?ExpenseReportInteractionState $state,
        ?int $messageId,
    ): bool;

    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        int $updateId,
    ): bool;
}

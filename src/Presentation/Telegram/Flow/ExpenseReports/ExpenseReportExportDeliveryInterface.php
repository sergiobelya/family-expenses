<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface ExpenseReportExportDeliveryInterface
{
    public function deliverByIdempotencyKey(string $idempotencyKey): void;

    public function deliverPendingForUser(TelegramFamilyMemberContext $context): bool;

    public function checkStatus(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
        int $messageId,
    ): void;

    public function retry(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
        int $messageId,
        int $updateId,
    ): void;
}

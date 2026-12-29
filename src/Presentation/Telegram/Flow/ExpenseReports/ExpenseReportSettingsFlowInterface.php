<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface ExpenseReportSettingsFlowInterface
{
    public function start(TelegramFamilyMemberContext $context, int $updateId): void;

    public function startFrom(TelegramFamilyMemberContext $context, ExpenseReportSession $source, int $updateId): void;

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
    ): int;

    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState = null,
    ): bool;

    public function handleText(
        string $text,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
    ): void;
}

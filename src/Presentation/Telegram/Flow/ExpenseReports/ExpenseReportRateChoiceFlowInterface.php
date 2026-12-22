<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface ExpenseReportRateChoiceFlowInterface
{
    /** @param list<string>|null $unavailableCurrencies */
    public function renderChoices(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
        ?array $unavailableCurrencies = null,
    ): void;
    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState,
    ): bool;

    public function handleText(
        string $text,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
    ): void;
}

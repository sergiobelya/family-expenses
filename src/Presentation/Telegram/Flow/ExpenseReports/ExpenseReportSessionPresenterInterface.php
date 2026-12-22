<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Presentation\Telegram\Interaction\UserInteractionState;

interface ExpenseReportSessionPresenterInterface
{
    public function present(
        ExpenseReportView $report,
        TelegramFamilyMemberContext $context,
        ?bool $timeGroupingExplicit = null,
    ): ExpenseReportSession;

    public function presentForDelivery(
        ExpenseReportView $report,
        ExpenseReportTelegramState $telegramState,
        ?UserInteractionState $interactionState,
    ): ExpenseReportSession;

    public function createRecoveryDeliveryState(
        ExpenseReportView $report,
        TelegramFamilyMemberContext $context,
    ): ?ExpenseReportTelegramState;

    /**
     * @param array<string, mixed> $extraData
     */
    public function saveInteraction(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        string $step,
        int $messageId,
        array $extraData = [],
    ): void;

    /**
     * @param array<string, mixed> $extraData
     */
    public function saveDeliveryInteraction(
        ExpenseReportTelegramState $telegramState,
        ExpenseReportSession $session,
        string $step,
        int $messageId,
        array $extraData = [],
    ): void;
}

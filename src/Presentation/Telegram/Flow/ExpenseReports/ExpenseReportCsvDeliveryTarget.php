<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionState;

final readonly class ExpenseReportCsvDeliveryTarget
{
    public function __construct(
        public ?ExpenseReportTelegramState $telegramState,
        public ?UserInteractionState $interactionState,
        public int $chatId,
        public string $language,
        public int $returnPage,
        public bool $isCurrentExport,
        public bool $canUpdateCard,
    ) {}
}

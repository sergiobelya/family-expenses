<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

interface ExpenseHistoryFilterHandlerInterface
{
    public function supports(ExpenseHistoryAction $action): bool;

    public function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryCallback $callback,
        ?ExpenseHistoryInteractionState $state,
    ): void;

    public function handleText(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): void;
}

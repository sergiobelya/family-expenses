<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

interface ExpenseDeleteHandlerInterface
{
    public function start(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ?ExpenseHistoryInteractionState $state,
        bool $stateBelongsToAnotherFlow,
    ): void;

    public function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryCallback $callback,
        ?ExpenseHistoryInteractionState $state,
        bool $stateBelongsToAnotherFlow,
    ): void;
}

<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

interface ExpenseEditHandlerInterface
{
    public function start(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ?ExpenseHistoryInteractionState $state,
    ): void;

    public function supportsCallback(?string $callbackData): bool;

    public function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state,
    ): void;

    public function handleText(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state,
    ): void;
}

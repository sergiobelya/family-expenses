<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface ExpenseHistoryDetailsOpenerInterface
{
    public function openSavedExpense(
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ?int $messageId,
    ): void;
}

<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface ExpenseCategoryCreationInterface
{
    public function start(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $prefillName = null,
    ): void;
}

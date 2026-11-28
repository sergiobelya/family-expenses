<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Domain\ExpenseDraft;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface ExpenseCategoryCreationInterface
{
    public function start(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?string $prefillName = null
    ): void;
}

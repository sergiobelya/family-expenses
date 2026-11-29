<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\Draft\ExpenseDraft;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use DateTimeImmutable;

final readonly class ExpenseDraftSession
{
    public function __construct(
        public ExpenseDraft $draft,
        public ExpenseDraftInteractionState $interaction,
    ) {
    }

    public static function createNew(
        TelegramFamilyMemberContext $context,
        ExpenseDraftStep $initialStep = ExpenseDraftStep::INITIAL,
        ?DateTimeImmutable $now = null,
    ): self {
        $now ??= new DateTimeImmutable();
        $draft = ExpenseDraft::createNew(
            $context->user->getId(),
            $context->activeFamily->getId(),
            $now
        );
        $interaction = ExpenseDraftInteractionState::createNew(
            $context->telegramUserId,
            $context->chatId,
            $initialStep,
            $now
        );
        $interaction->synchronizeWithDraft($draft->updatedAt);

        return new self($draft, $interaction);
    }
}

<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\ExpenseDraftService;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseConversionReviewStateStore
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionRepository,
    ) {}

    public function save(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $this->draftService->saveDraft(
            $session->draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $this->interactionRepository->saveInteractionState($session->draft, $session->interaction);
    }
}

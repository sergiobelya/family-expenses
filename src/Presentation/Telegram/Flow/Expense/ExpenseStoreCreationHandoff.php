<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Expense\Application\ExpenseDraftService;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Catalog\StoreEntryScreen;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseStoreCreationHandoff
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private UserInteractionStateRepositoryInterface $stateRepository,
        private StoreEntryScreen $storeEntryScreen,
        private TranslatorInterface $translator,
    ) {}

    public function start(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $prefillName = null,
    ): void {
        $draftSession->interaction->clearPendingCreatedStore();
        $draftSession->interaction->setStep(ExpenseDraftStep::STORE, null, 'store');
        $this->draftService->pauseDraft(
            $draftSession->draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $draftSession->interaction->synchronizeWithDraft($draftSession->draft->updatedAt);
        $this->interactionStateRepository->saveInteractionState(
            $draftSession->draft,
            $draftSession->interaction,
        );

        $returnContext = [
            'user_id' => (string) $draftSession->draft->userId,
            'family_id' => (string) $draftSession->draft->familyId,
            'telegram_user_id' => $draftSession->interaction->telegramUserId,
            'chat_id' => $draftSession->interaction->chatId,
            'draft_token' => $draftSession->draft->idempotencyKey,
            'return_step' => 'amount',
            'expires_at' => $draftSession->draft->expiresAt->format('Y-m-d H:i T'),
        ];
        $returnContext['pause_message'] = $this->pauseMessage($context, $draftSession);

        $this->stateRepository->clear($context->telegramUserId);
        $this->storeEntryScreen->startNameInput(
            $context,
            'create',
            prefill: $prefillName,
            expenseReturnContext: $returnContext,
        );
    }

    public function pauseMessage(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): string {
        return $this->translator->trans('expense.add.draft.paused_for_creation', [
            '%{expires_at}' => $draft->draft->expiresAt->format('Y-m-d H:i T'),
            '%{entity_name}' => $this->translator->trans('expense.add.store.entity_name', [], null, $context->language),
            '%{section_name}' => $this->translator->trans('expense.add.store.section_name', [], null, $context->language),
        ], null, $context->language);
    }
}

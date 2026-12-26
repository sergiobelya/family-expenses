<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraftConcurrencyException;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Catalog\StoreCreationReturnObserverInterface;

final readonly class ExpenseStoreCreationReturnObserver implements StoreCreationReturnObserverInterface
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
    ) {}

    /**
     * @param array<string, mixed> $returnContext
     */
    #[\Override]
    public function onStoreCreated(
        TelegramFamilyMemberContext $context,
        array $returnContext,
        StoreId $storeId,
        ?CategoryId $defaultCategoryId,
    ): void {
        if (!$this->returnContextMatches($context, $returnContext)) {
            return;
        }

        $userId = $context->user->getId();
        $familyId = $context->activeFamily->familyId;
        $draft = $this->draftService->findDraft($userId, $familyId);
        $interaction = $this->interactionStateRepository->findInteractionState($userId, $familyId);
        if (
            $draft === null
            || $interaction === null
            || $draft->status !== ExpenseDraftStatus::PAUSED
            || $draft->isExpired()
            || !$interaction->isSynchronizedWithDraft($draft->updatedAt)
            || $interaction->currentStep !== ExpenseDraftStep::STORE
            || $interaction->returnStep !== 'store'
            || !hash_equals($draft->idempotencyKey, (string) ($returnContext['draft_token'] ?? ''))
            || $interaction->telegramUserId !== $context->telegramUserId
            || $interaction->chatId !== $context->chatId
        ) {
            return;
        }

        $interaction->setPendingCreatedStore($storeId, $defaultCategoryId);
        try {
            $this->interactionStateRepository->saveInteractionState($draft, $interaction);
        } catch (ExpenseDraftConcurrencyException) {
            // The store is still created; the user can select it from the store picker if the draft changed concurrently.
        }
    }

    /**
     * @param array<string, mixed> $returnContext
     */
    private function returnContextMatches(TelegramFamilyMemberContext $context, array $returnContext): bool
    {
        return ($returnContext['user_id'] ?? null) === (string) $context->user->getId()
            && ($returnContext['family_id'] ?? null) === (string) $context->activeFamily->familyId
            && ($returnContext['telegram_user_id'] ?? null) === $context->telegramUserId
            && ($returnContext['chat_id'] ?? null) === $context->chatId
            && is_string($returnContext['draft_token'] ?? null)
            && ($returnContext['return_step'] ?? null) === 'amount';
    }
}

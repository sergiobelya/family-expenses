<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use DateTimeImmutable;

final class ExpenseDraftInteractionState
{
    public function __construct(
        public int $telegramUserId,
        public int $chatId,
        public ExpenseDraftStep $currentStep,
        public ?string $awaitingInput,
        public ?string $returnStep,
        public ?int $cardMessageId,
        public int $cardRevision,
        public ?string $storeSearchQuery,
        public ?string $currencySearchQuery,
        public int $currencyPage,
        public ExpenseDraftCategoryState $categoryFlow,
        public DateTimeImmutable $updatedAt,
        public ?DateTimeImmutable $draftUpdatedAt = null,
        public ?int $persistenceRevision = null,
        public ?ExpenseDraftStep $cancelPreviousStep = null,
        public ?string $cancelAwaitingInput = null,
        public ?string $cancelReturnStep = null,
        public ?StoreId $pendingCreatedStoreId = null,
        public ?CategoryId $pendingCreatedStoreDefaultCategoryId = null,
    ) {}

    public static function createNew(
        int $telegramUserId,
        int $chatId,
        ExpenseDraftStep $initialStep = ExpenseDraftStep::INITIAL,
        ?DateTimeImmutable $now = null,
    ): self {
        return new self(
            telegramUserId: $telegramUserId,
            chatId: $chatId,
            currentStep: $initialStep,
            awaitingInput: null,
            returnStep: null,
            cardMessageId: null,
            cardRevision: 0,
            storeSearchQuery: null,
            currencySearchQuery: null,
            currencyPage: 0,
            categoryFlow: new ExpenseDraftCategoryState(),
            updatedAt: $now ?? new DateTimeImmutable(),
        );
    }

    public function setStep(
        ExpenseDraftStep $step,
        ?string $awaitingInput = null,
        ?string $returnStep = null,
    ): void {
        if (
            $this->currentStep === $step
            && $this->awaitingInput === $awaitingInput
            && $this->returnStep === $returnStep
        ) {
            return;
        }

        $this->currentStep = $step;
        $this->awaitingInput = $awaitingInput;
        $this->returnStep = $returnStep;
        $this->recordInteractionChange();
    }

    /**
     * Keep callbacks valid when a card is re-anchored to a different Telegram message.
     */
    public function setCardMessage(int $messageId): void
    {
        $this->cardMessageId = $messageId;
    }

    public function setStoreSearchQuery(?string $query): void
    {
        if ($this->storeSearchQuery === $query) {
            return;
        }

        $this->storeSearchQuery = $query;
        $this->recordInteractionChange();
    }

    public function setPendingCreatedStore(StoreId $storeId, ?CategoryId $defaultCategoryId): void
    {
        if (
            $this->pendingCreatedStoreId?->equals($storeId) === true
            && $this->sameCategoryId($this->pendingCreatedStoreDefaultCategoryId, $defaultCategoryId)
        ) {
            return;
        }

        $this->pendingCreatedStoreId = $storeId;
        $this->pendingCreatedStoreDefaultCategoryId = $defaultCategoryId;
        $this->recordInteractionChange();
    }

    public function clearPendingCreatedStore(): void
    {
        if ($this->pendingCreatedStoreId === null && $this->pendingCreatedStoreDefaultCategoryId === null) {
            return;
        }

        $this->pendingCreatedStoreId = null;
        $this->pendingCreatedStoreDefaultCategoryId = null;
        $this->recordInteractionChange();
    }

    public function setCurrencySearchQuery(?string $query): void
    {
        if ($this->currencySearchQuery === $query) {
            return;
        }

        $this->currencySearchQuery = $query;
        $this->recordInteractionChange();
    }

    public function setCurrencyPage(int $page): void
    {
        $page = max(0, $page);
        if ($this->currencyPage === $page) {
            return;
        }

        $this->currencyPage = $page;
        $this->recordInteractionChange();
    }

    public function setCategoryFlowState(
        ?string $searchQuery,
        int $page,
        ?CategoryId $targetCategoryId = null,
        ?int $targetRow = null,
        bool $useRemaining = false,
    ): void {
        $nextState = new ExpenseDraftCategoryState(
            $searchQuery,
            max(0, $page),
            $targetCategoryId,
            $targetRow,
            $useRemaining,
        );
        if ($this->categoryFlow->equals($nextState)) {
            return;
        }

        $this->categoryFlow = $nextState;
        $this->recordInteractionChange();
    }

    public function invalidateCallbacks(): void
    {
        $this->recordInteractionChange();
    }

    public function beginCancel(): void
    {
        $this->cancelPreviousStep = $this->currentStep;
        $this->cancelAwaitingInput = $this->awaitingInput;
        $this->cancelReturnStep = $this->returnStep;
        $this->setStep(ExpenseDraftStep::CANCEL_CONFIRM);
    }

    public function keepEditing(): bool
    {
        $previousStep = $this->cancelPreviousStep;
        if ($previousStep === null) {
            return false;
        }

        $this->setStep(
            $previousStep,
            $this->cancelAwaitingInput,
            $this->cancelReturnStep,
        );
        $this->cancelPreviousStep = null;
        $this->cancelAwaitingInput = null;
        $this->cancelReturnStep = null;
        return true;
    }

    public function synchronizeWithDraft(DateTimeImmutable $draftUpdatedAt): void
    {
        $this->draftUpdatedAt = $draftUpdatedAt;
    }

    public function isSynchronizedWithDraft(DateTimeImmutable $draftUpdatedAt): bool
    {
        return $this->draftUpdatedAt?->format('U.u') === $draftUpdatedAt->format('U.u');
    }

    private function recordInteractionChange(): void
    {
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    private function sameCategoryId(?CategoryId $first, ?CategoryId $second): bool
    {
        if ($first === null || $second === null) {
            return $first === $second;
        }

        return $first->equals($second);
    }
}

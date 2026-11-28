<?php

namespace App\Expense\Domain;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;

/**
 * Expense draft data stored in Redis.
 *
 * Mutable DTO — modified in-place by Telegram flow handlers.
 * Scoped to (user_id, family_id) tuple — at most one non-terminal draft per tuple.
 * Active/Paused drafts expire 24 hours after last meaningful change.
 *
 * @see docs/specs/add_expense.md §8.1
 */
final class ExpenseDraft
{
    /** @internal Use createNew() for new drafts; Redis hydration uses its serializer. */
    public function __construct(
        public ExpenseDraftStatus $status,
        public UserId $userId,
        public FamilyId $familyId,
        public int $telegramUserId,
        public int $chatId,
        public ExpenseDraftStep $currentStep,
        public ?string $awaitingInput,
        public ?string $returnStep,
        public ?int $cardMessageId,
        public int $cardRevision,
        public ?StoreId $storeId,
        public ?CategoryId $defaultCategoryId,
        public ?string $storeSearchQuery,
        public ?string $amount,
        public ?string $currency,
        /** @var list<ExpenseDraftAllocation> */
        public array $categoryAllocations,
        public bool $categoryCustomized,
        public ?DateTimeImmutable $purchaseDate,
        public string $idempotencyKey,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public DateTimeImmutable $expiresAt,
        public ?string $currencySearchQuery = null,
        public int $currencyPage = 0,
        public ExpenseDraftCategoryState $categoryFlow = new ExpenseDraftCategoryState(),
    ) {
    }

    /**
     * Create a new draft in Active state.
     */
    public static function createNew(
        UserId $userId,
        FamilyId $familyId,
        int $telegramUserId,
        int $chatId,
        DateTimeImmutable $now,
        int $ttlSeconds = 86400,
    ): self {
        return new self(
            status: ExpenseDraftStatus::ACTIVE,
            userId: $userId,
            familyId: $familyId,
            telegramUserId: $telegramUserId,
            chatId: $chatId,
            currentStep: ExpenseDraftStep::INITIAL,
            awaitingInput: null,
            returnStep: null,
            cardMessageId: null,
            cardRevision: 0,
            storeId: null,
            defaultCategoryId: null,
            storeSearchQuery: null,
            amount: null,
            currency: null,
            categoryAllocations: [],
            categoryCustomized: false,
            purchaseDate: null,
            idempotencyKey: self::generateIdempotencyKey(),
            createdAt: $now,
            updatedAt: $now,
            expiresAt: $now->modify("+{$ttlSeconds} seconds"),
        );
    }

    public function setStatus(ExpenseDraftStatus $status): void
    {
        $this->status = $status;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function setStep(ExpenseDraftStep $step, ?string $awaitingInput = null, ?string $returnStep = null): void
    {
        $this->currentStep = $step;
        $this->awaitingInput = $awaitingInput;
        $this->returnStep = $returnStep;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Keep callbacks on a re-rendered card valid without changing the draft revision when its Telegram message changes.
     */
    public function setCardMessage(int $messageId): void
    {
        $this->cardMessageId = $messageId;
    }

    public function setStore(StoreId $storeId, ?CategoryId $defaultCategoryId = null): void
    {
        $this->storeId = $storeId;
        $this->defaultCategoryId = $defaultCategoryId;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function setStoreSearchQuery(?string $query): void
    {
        $this->storeSearchQuery = $query;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function setAmount(string $amount, string $currency): void
    {
        $this->amount = $amount;
        $this->currency = $currency;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function setCurrency(string $currency): void
    {
        $this->currency = $currency;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function setCurrencySearchQuery(?string $query): void
    {
        if ($this->currencySearchQuery === $query) {
            return;
        }

        $this->currencySearchQuery = $query;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function setCurrencyPage(int $page): void
    {
        $page = max(0, $page);
        if ($this->currencyPage === $page) {
            return;
        }

        $this->currencyPage = $page;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function setCategoryFlowState(
        ?string $searchQuery,
        int $page,
        ?CategoryId $targetCategoryId = null,
        ?int $targetRow = null,
        bool $useRemaining = false
    ): void {
        $nextState = new ExpenseDraftCategoryState($searchQuery, max(0, $page), $targetCategoryId, $targetRow, $useRemaining);
        if ($this->categoryFlow->equals($nextState)) {
            return;
        }

        $this->categoryFlow = $nextState;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** @param list<ExpenseDraftAllocation> $allocations */
    public function setCategoryAllocations(array $allocations, bool $customized = true): void
    {
        $this->categoryAllocations = $allocations;
        $this->categoryCustomized = $customized;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function setPurchaseDate(DateTimeImmutable $date): void
    {
        $this->purchaseDate = $date;
        $this->cardRevision++;
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Refresh the expiry time (24 hours from now).
     */
    public function refreshExpiry(int $ttlSeconds = 86400): void
    {
        $this->expiresAt = (new DateTimeImmutable())->modify("+{$ttlSeconds} seconds");
        $this->updatedAt = new DateTimeImmutable();
    }

    public function isExpired(): bool
    {
        return (new DateTimeImmutable()) >= $this->expiresAt;
    }

    private static function generateIdempotencyKey(): string
    {
        return bin2hex(random_bytes(16));
    }
}

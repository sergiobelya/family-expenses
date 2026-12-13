<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Result\ExpenseHistoryItem;

final readonly class ExpenseHistoryInteractionState
{
    public const string FLOW = 'expense_history';

    /**
     * @param list<ExpenseId> $expenseIds
     * @param list<string> $selectorOptionIds
     */
    public function __construct(
        public FamilyId $familyId,
        public int $chatId,
        public int $cardMessageId,
        public int $pageNumber,
        public int $pageSize,
        public ?string $previousCursor,
        public ?string $nextCursor,
        public array $expenseIds,
        public ExpenseHistoryFilters $filters,
        public ?string $currentCursor = null,
        public ExpenseHistoryView $view = ExpenseHistoryView::PAGE,
        public ?ExpenseHistoryFilters $editingFilters = null,
        public int $selectorPage = 0,
        public array $selectorOptionIds = [],
        public ?string $editingCurrency = null,
        public ?ExpenseEditSession $editSession = null,
        public ?ExpenseId $pendingDeleteExpenseId = null,
    ) {}

    /**
     * @param PaginationPage<ExpenseHistoryItem> $page
     */
    public static function forPage(
        FamilyId $familyId,
        int $chatId,
        int $cardMessageId,
        PaginationPage $page,
        ExpenseHistoryFilters $filters,
        ?string $currentCursor = null,
    ): self {
        return new self(
            familyId: $familyId,
            chatId: $chatId,
            cardMessageId: $cardMessageId,
            pageNumber: $page->pageNumber,
            pageSize: $page->pageSize,
            previousCursor: $page->previousCursor,
            nextCursor: $page->nextCursor,
            expenseIds: array_map(
                static fn(ExpenseHistoryItem $item): ExpenseId => $item->expenseId,
                $page->items,
            ),
            filters: $filters,
            currentCursor: $currentCursor,
        );
    }

    public static function forSavedExpenseCard(
        FamilyId $familyId,
        int $chatId,
        int $cardMessageId,
        int $pageSize,
        ExpenseId $expenseId,
    ): self {
        return new self(
            familyId: $familyId,
            chatId: $chatId,
            cardMessageId: $cardMessageId,
            pageNumber: 1,
            pageSize: $pageSize,
            previousCursor: null,
            nextCursor: null,
            expenseIds: [$expenseId],
            filters: new ExpenseHistoryFilters(),
        );
    }

    public static function fromUserState(?UserInteractionState $state): ?self
    {
        return $state === null ? null : ExpenseHistoryInteractionStateSerializer::restore($state);
    }

    public function toUserState(int $telegramUserId): UserInteractionState
    {
        return ExpenseHistoryInteractionStateSerializer::serialize($this, $telegramUserId);
    }

    public function isForCard(FamilyId $familyId, int $chatId, int $messageId): bool
    {
        return $this->familyId->equals($familyId)
            && $this->chatId === $chatId
            && $this->cardMessageId === $messageId;
    }

    public function matchesCursor(ExpenseHistoryAction $action, ?string $cursor): bool
    {
        return match ($action) {
            ExpenseHistoryAction::PREVIOUS => $cursor !== null && $cursor === $this->previousCursor,
            ExpenseHistoryAction::NEXT => $cursor !== null && $cursor === $this->nextCursor,
            default => false,
        };
    }

    public function containsExpense(ExpenseId $expenseId): bool
    {
        foreach ($this->expenseIds as $currentId) {
            if ($currentId->equals($expenseId)) {
                return true;
            }
        }

        return false;
    }

    public function hasSelectorOption(string $id): bool
    {
        return in_array($id, $this->selectorOptionIds, true);
    }

    public function hasFilters(): bool
    {
        return $this->filters->isActive();
    }

    public function withCardMessageId(int $messageId): self
    {
        return clone($this, ['cardMessageId' => $messageId]);
    }

    public function withEditSession(?ExpenseEditSession $editSession): self
    {
        return clone($this, ['editSession' => $editSession]);
    }

    public function withDeleteConfirmation(ExpenseId $expenseId): self
    {
        return clone($this, [
            'view' => ExpenseHistoryView::DELETE_CONFIRMATION,
            'editingFilters' => null,
            'selectorPage' => 0,
            'selectorOptionIds' => [],
            'editingCurrency' => null,
            'editSession' => null,
            'pendingDeleteExpenseId' => $expenseId,
        ]);
    }

    public function clearDeleteConfirmation(): self
    {
        return clone($this, [
            'view' => ExpenseHistoryView::PAGE,
            'pendingDeleteExpenseId' => null,
        ]);
    }

    /**
     * @param list<string> $selectorOptionIds
     */
    public function transitionTo(
        ExpenseHistoryView $view,
        ?ExpenseHistoryFilters $editingFilters = null,
        int $selectorPage = 0,
        array $selectorOptionIds = [],
        ?string $editingCurrency = null,
    ): self {
        return clone($this, [
            'view' => $view,
            'editingFilters' => $editingFilters,
            'selectorPage' => $selectorPage,
            'selectorOptionIds' => $selectorOptionIds,
            'editingCurrency' => $editingCurrency,
            'pendingDeleteExpenseId' => null,
        ]);
    }

    /**
     * @param list<string> $selectorOptionIds
     */
    public function withSelectorOptions(int $page, array $selectorOptionIds): self
    {
        return clone($this, [
            'selectorPage' => $page,
            'selectorOptionIds' => $selectorOptionIds,
        ]);
    }
}

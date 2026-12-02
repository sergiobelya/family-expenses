<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Query\ExpenseHistoryItem;
use DateTimeImmutable;
use UnexpectedValueException;
use Throwable;

final readonly class ExpenseHistoryInteractionState
{
    public const string FLOW = 'expense_history';

    /**
     * @param list<ExpenseId> $expenseIds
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

    public static function fromUserState(UserInteractionState $state): ?self
    {
        if ($state->flow !== self::FLOW) {
            return null;
        }

        try {
            self::validatePayload($state->data);
            $filters = self::restoreFilters($state->data['filters']);
            $expenseIds = self::restoreExpenseIds($state->data['expense_ids']);
            if ($filters === null || $expenseIds === null) {
                return null;
            }

            return new self(
                familyId: FamilyId::fromString($state->data['family_id']),
                chatId: $state->data['chat_id'],
                cardMessageId: $state->data['card_message_id'],
                pageNumber: $state->data['page_number'],
                pageSize: $state->data['page_size'],
                previousCursor: $state->data['previous_cursor'],
                nextCursor: $state->data['next_cursor'],
                expenseIds: $expenseIds,
                filters: $filters,
                currentCursor: $state->data['current_cursor'] ?? null,
            );
        } catch (Throwable) {
            return null;
        }
    }

    public function toUserState(int $telegramUserId): UserInteractionState
    {
        return new UserInteractionState(
            telegramUserId: $telegramUserId,
            flow: self::FLOW,
            step: 'page',
            data: $this->serializeData(),
        );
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

    public function withCardMessageId(int $messageId): self
    {
        return clone($this, ['cardMessageId' => $messageId]);
    }

    public function hasFilters(): bool
    {
        return $this->filters->storeId !== null
            || $this->filters->categoryId !== null
            || $this->filters->purchaseDateFrom !== null
            || $this->filters->purchaseDateTo !== null
            || $this->filters->amountFromMinorUnits !== null
            || $this->filters->amountToMinorUnits !== null
            || $this->filters->currency !== null;
    }

    /**
     * @param array<string, mixed> $data
     * @phpstan-assert array{
     *     family_id: string,
     *     chat_id: int,
     *     card_message_id: int,
     *     page_number: int,
     *     page_size: int,
     *     previous_cursor: string|null,
     *     next_cursor: string|null,
     *     current_cursor?: string|null,
     *     expense_ids: list<mixed>,
     *     filters: array<string, mixed>
     * } $data
     */
    private static function validatePayload(array $data): void
    {
        if (
            !self::hasValidPageMetadata($data)
            || !self::hasValidCursors($data)
            || !self::hasValidCollections($data)
        ) {
            throw new UnexpectedValueException('The stored expense history state is invalid.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function hasValidPageMetadata(array $data): bool
    {
        return is_string($data['family_id'] ?? null)
            && is_int($data['chat_id'] ?? null)
            && $data['chat_id'] > 0
            && is_int($data['card_message_id'] ?? null)
            && $data['card_message_id'] > 0
            && is_int($data['page_number'] ?? null)
            && $data['page_number'] > 0
            && is_int($data['page_size'] ?? null)
            && $data['page_size'] > 0;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function hasValidCursors(array $data): bool
    {
        return array_key_exists('previous_cursor', $data)
            && ($data['previous_cursor'] === null || is_string($data['previous_cursor']))
            && array_key_exists('next_cursor', $data)
            && ($data['next_cursor'] === null || is_string($data['next_cursor']))
            && (!array_key_exists('current_cursor', $data)
                || $data['current_cursor'] === null
                || is_string($data['current_cursor']));
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function hasValidCollections(array $data): bool
    {
        return is_array($data['expense_ids'] ?? null)
            && array_is_list($data['expense_ids'])
            && is_array($data['filters'] ?? null);
    }

    /**
     * @param list<mixed> $values
     * @return list<ExpenseId>|null
     */
    private static function restoreExpenseIds(array $values): ?array
    {
        $expenseIds = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                return null;
            }
            $expenseIds[] = ExpenseId::fromString($value);
        }

        return $expenseIds;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeData(): array
    {
        return [
            'family_id' => $this->familyId->toRfc4122(),
            'chat_id' => $this->chatId,
            'card_message_id' => $this->cardMessageId,
            'page_number' => $this->pageNumber,
            'page_size' => $this->pageSize,
            'previous_cursor' => $this->previousCursor,
            'next_cursor' => $this->nextCursor,
            'current_cursor' => $this->currentCursor,
            'expense_ids' => array_map(
                static fn(ExpenseId $expenseId): string => $expenseId->toRfc4122(),
                $this->expenseIds,
            ),
            'filters' => self::filtersToArray($this->filters),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function restoreFilters(array $data): ?ExpenseHistoryFilters
    {
        if (!self::hasValidFilterPayload($data)) {
            return null;
        }

        /** @var array{
         *     store_id: string|null,
         *     category_id: string|null,
         *     purchase_date_from: string|null,
         *     purchase_date_to: string|null,
         *     amount_from_minor_units: string|null,
         *     amount_to_minor_units: string|null,
         *     currency: string|null
         * } $data
         */
        return new ExpenseHistoryFilters(
            storeId: $data['store_id'] !== null ? StoreId::fromString($data['store_id']) : null,
            categoryId: $data['category_id'] !== null ? CategoryId::fromString($data['category_id']) : null,
            purchaseDateFrom: $data['purchase_date_from'] !== null
                ? new DateTimeImmutable($data['purchase_date_from'])
                : null,
            purchaseDateTo: $data['purchase_date_to'] !== null
                ? new DateTimeImmutable($data['purchase_date_to'])
                : null,
            amountFromMinorUnits: $data['amount_from_minor_units'],
            amountToMinorUnits: $data['amount_to_minor_units'],
            currency: $data['currency'],
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function hasValidFilterPayload(array $data): bool
    {
        foreach ([
            'store_id',
            'category_id',
            'purchase_date_from',
            'purchase_date_to',
            'amount_from_minor_units',
            'amount_to_minor_units',
            'currency',
        ] as $key) {
            if (!array_key_exists($key, $data) || ($data[$key] !== null && !is_string($data[$key]))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string|null>
     */
    private static function filtersToArray(ExpenseHistoryFilters $filters): array
    {
        return [
            'store_id' => $filters->storeId?->toRfc4122(),
            'category_id' => $filters->categoryId?->toRfc4122(),
            'purchase_date_from' => $filters->purchaseDateFrom?->format(DateTimeImmutable::ATOM),
            'purchase_date_to' => $filters->purchaseDateTo?->format(DateTimeImmutable::ATOM),
            'amount_from_minor_units' => $filters->amountFromMinorUnits,
            'amount_to_minor_units' => $filters->amountToMinorUnits,
            'currency' => $filters->currency,
        ];
    }
}

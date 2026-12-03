<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use DateTimeImmutable;
use Throwable;

final readonly class ExpenseHistoryInteractionStateSerializer
{
    public static function restore(UserInteractionState $state): ?ExpenseHistoryInteractionState
    {
        if ($state->flow !== ExpenseHistoryInteractionState::FLOW) {
            return null;
        }

        $view = ExpenseHistoryView::tryFrom($state->step);
        if ($view === null) {
            return null;
        }

        try {
            return self::restorePayload($state, $view);
        } catch (Throwable) {
            return null;
        }
    }

    public static function serialize(ExpenseHistoryInteractionState $state, int $telegramUserId): UserInteractionState
    {
        return new UserInteractionState(
            telegramUserId: $telegramUserId,
            flow: ExpenseHistoryInteractionState::FLOW,
            step: $state->view->value,
            data: [
                'family_id' => $state->familyId->toRfc4122(),
                'chat_id' => $state->chatId,
                'card_message_id' => $state->cardMessageId,
                'page_number' => $state->pageNumber,
                'page_size' => $state->pageSize,
                'previous_cursor' => $state->previousCursor,
                'next_cursor' => $state->nextCursor,
                'current_cursor' => $state->currentCursor,
                'expense_ids' => array_map(
                    static fn(ExpenseId $id): string => $id->toRfc4122(),
                    $state->expenseIds,
                ),
                'filters' => self::filtersToArray($state->filters),
                'editing_filters' => $state->editingFilters === null
                    ? null
                    : self::filtersToArray($state->editingFilters),
                'selector_page' => $state->selectorPage,
                'selector_option_ids' => $state->selectorOptionIds,
                'editing_currency' => $state->editingCurrency,
                'edit_session' => $state->editSession === null
                    ? null
                    : ExpenseEditSessionSerializer::serialize($state->editSession),
                'pending_delete_expense_id' => $state->pendingDeleteExpenseId?->toRfc4122(),
            ],
        );
    }

    private static function restorePayload(
        UserInteractionState $state,
        ExpenseHistoryView $view,
    ): ?ExpenseHistoryInteractionState {
        $data = $state->data;
        if (!self::hasValidPageData($data) || !self::hasValidCursors($data)) {
            return null;
        }

        $filters = self::restoreFilters($data['filters'] ?? null);
        $editingFilters = self::restoreFilters($data['editing_filters'] ?? null);
        $expenseIds = self::restoreExpenseIds($data['expense_ids'] ?? null);
        $selectorPage = $data['selector_page'] ?? 0;
        $selectorOptionIds = $data['selector_option_ids'] ?? [];
        $editingCurrency = $data['editing_currency'] ?? null;
        $editSessionData = $data['edit_session'] ?? null;
        $pendingDeleteIdData = $data['pending_delete_expense_id'] ?? null;
        $editSession = $editSessionData === null || !is_array($editSessionData)
            ? null
            : ExpenseEditSessionSerializer::restore($editSessionData);
        $pendingDeleteExpenseId = is_string($pendingDeleteIdData)
            ? ExpenseId::fromString($pendingDeleteIdData)
            : null;
        if (
            $filters === null
            || $expenseIds === null
            || ($view !== ExpenseHistoryView::PAGE
                && $view !== ExpenseHistoryView::DELETE_CONFIRMATION
                && $editingFilters === null)
            || !is_int($selectorPage)
            || $selectorPage < 0
            || !self::isStringList($selectorOptionIds)
            || ($editingCurrency !== null && !is_string($editingCurrency))
            || ($pendingDeleteIdData !== null && !is_string($pendingDeleteIdData))
            || (($view === ExpenseHistoryView::DELETE_CONFIRMATION) !== ($pendingDeleteExpenseId !== null))
            || ($editSessionData !== null && ($editSession === null || $view !== ExpenseHistoryView::PAGE))
        ) {
            return null;
        }

        return new ExpenseHistoryInteractionState(
            familyId: FamilyId::fromString($data['family_id']),
            chatId: $data['chat_id'],
            cardMessageId: $data['card_message_id'],
            pageNumber: $data['page_number'],
            pageSize: $data['page_size'],
            previousCursor: $data['previous_cursor'],
            nextCursor: $data['next_cursor'],
            expenseIds: $expenseIds,
            filters: $filters,
            currentCursor: $data['current_cursor'] ?? null,
            view: $view,
            editingFilters: $editingFilters,
            selectorPage: $selectorPage,
            selectorOptionIds: $selectorOptionIds,
            editingCurrency: $editingCurrency,
            editSession: $editSession,
            pendingDeleteExpenseId: $pendingDeleteExpenseId,
        );
    }

    /** @param array<string, mixed> $data */
    private static function hasValidPageData(array $data): bool
    {
        return is_string($data['family_id'] ?? null)
            && is_int($data['chat_id'] ?? null) && $data['chat_id'] > 0
            && is_int($data['card_message_id'] ?? null) && $data['card_message_id'] > 0
            && is_int($data['page_number'] ?? null) && $data['page_number'] > 0
            && is_int($data['page_size'] ?? null) && $data['page_size'] > 0
            && is_array($data['filters'] ?? null)
            && is_array($data['expense_ids'] ?? null)
            && array_is_list($data['expense_ids']);
    }

    /** @param array<string, mixed> $data */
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
     * @param mixed $value
     * @return list<ExpenseId>|null
     */
    private static function restoreExpenseIds(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }

        $ids = [];
        foreach ($value as $id) {
            if (!is_string($id)) {
                return null;
            }
            $ids[] = ExpenseId::fromString($id);
        }

        return $ids;
    }

    /**
     * @param mixed $value
     */
    private static function restoreFilters(mixed $value): ?ExpenseHistoryFilters
    {
        if ($value === null || !is_array($value) || !self::hasValidFilterData($value)) {
            return null;
        }

        $storeIds = self::restoreStoreIds($value);
        $categoryIds = self::restoreCategoryIds($value);
        if ($storeIds === null || $categoryIds === null) {
            return null;
        }

        return new ExpenseHistoryFilters(
            storeIds: $storeIds,
            categoryIds: $categoryIds,
            purchaseDateFrom: $value['purchase_date_from'] !== null
                ? new DateTimeImmutable($value['purchase_date_from'])
                : null,
            purchaseDateTo: $value['purchase_date_to'] !== null
                ? new DateTimeImmutable($value['purchase_date_to'])
                : null,
            amountFromMinorUnits: $value['amount_from_minor_units'],
            amountToMinorUnits: $value['amount_to_minor_units'],
            currency: $value['currency'],
        );
    }

    /** @param array<string, mixed> $data */
    private static function hasValidFilterData(array $data): bool
    {
        foreach ([
            'purchase_date_from', 'purchase_date_to', 'amount_from_minor_units', 'amount_to_minor_units', 'currency',
        ] as $key) {
            if (!array_key_exists($key, $data) || ($data[$key] !== null && !is_string($data[$key]))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<StoreId>|null
     */
    private static function restoreStoreIds(array $data): ?array
    {
        if (!array_key_exists('store_ids', $data)) {
            if (!array_key_exists('store_id', $data)) {
                return null;
            }
            if ($data['store_id'] === null) {
                return [];
            }
            if (!is_string($data['store_id'])) {
                return null;
            }

            return [StoreId::fromString($data['store_id'])];
        }

        if (!is_array($data['store_ids']) || !array_is_list($data['store_ids'])) {
            return null;
        }

        $ids = [];
        foreach ($data['store_ids'] as $id) {
            if (!is_string($id)) {
                return null;
            }
            $ids[] = StoreId::fromString($id);
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<CategoryId>|null
     */
    private static function restoreCategoryIds(array $data): ?array
    {
        if (!array_key_exists('category_ids', $data)) {
            if (!array_key_exists('category_id', $data)) {
                return null;
            }
            if ($data['category_id'] === null) {
                return [];
            }
            if (!is_string($data['category_id'])) {
                return null;
            }

            return [CategoryId::fromString($data['category_id'])];
        }

        if (!is_array($data['category_ids']) || !array_is_list($data['category_ids'])) {
            return null;
        }

        $ids = [];
        foreach ($data['category_ids'] as $id) {
            if (!is_string($id)) {
                return null;
            }
            $ids[] = CategoryId::fromString($id);
        }

        return $ids;
    }

    /** @return array<string, list<string>|string|null> */
    private static function filtersToArray(ExpenseHistoryFilters $filters): array
    {
        return [
            'store_ids' => array_map(static fn(StoreId $id): string => $id->toRfc4122(), $filters->storeIds),
            'category_ids' => array_map(static fn(CategoryId $id): string => $id->toRfc4122(), $filters->categoryIds),
            'purchase_date_from' => $filters->purchaseDateFrom?->format(DateTimeImmutable::ATOM),
            'purchase_date_to' => $filters->purchaseDateTo?->format(DateTimeImmutable::ATOM),
            'amount_from_minor_units' => $filters->amountFromMinorUnits,
            'amount_to_minor_units' => $filters->amountToMinorUnits,
            'currency' => $filters->currency,
        ];
    }

    /** @param mixed $value @phpstan-assert-if-true list<string> $value */
    private static function isStringList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    }
}

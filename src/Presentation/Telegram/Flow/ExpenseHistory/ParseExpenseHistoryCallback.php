<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Presentation\Telegram\CallbackActions;
use InvalidArgumentException;

final readonly class ParseExpenseHistoryCallback
{
    public function __invoke(?string $data): ?ExpenseHistoryCallback
    {
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTERS) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::FILTERS);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_CLEAR_FILTERS) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::CLEAR_FILTERS);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_BACK) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::BACK);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::DELETE_CONFIRM);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_DELETE_KEEP) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::DELETE_KEEP);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_APPLY_FILTERS) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::APPLY_FILTERS);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_BACK) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_BACK);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_STORE) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_STORE);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_CATEGORY) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_CATEGORY);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_DATE) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_DATE);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_AMOUNT) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_AMOUNT);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_CURRENCY) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_CURRENCY);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_ALL) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_CLEAR_ALL);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_STORE) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::CLEAR_STORE);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_CATEGORY) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::CLEAR_CATEGORY);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_DATE) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::CLEAR_DATE);
        }
        if ($data === CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_AMOUNT) {
            return new ExpenseHistoryCallback(ExpenseHistoryAction::CLEAR_AMOUNT);
        }

        return $this->parsePrefixedCallback($data);
    }

    private function parsePrefixedCallback(?string $data): ?ExpenseHistoryCallback
    {
        if ($data === null) {
            return null;
        }

        foreach ([
            CallbackActions::EXPENSE_HISTORY_PREVIOUS_PREFIX => ExpenseHistoryAction::PREVIOUS,
            CallbackActions::EXPENSE_HISTORY_NEXT_PREFIX => ExpenseHistoryAction::NEXT,
        ] as $prefix => $action) {
            if (str_starts_with($data, $prefix)) {
                $cursor = substr($data, strlen($prefix));

                return $cursor === '' ? null : new ExpenseHistoryCallback($action, cursor: $cursor);
            }
        }

        foreach ([
            CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX => ExpenseHistoryAction::OPEN,
            CallbackActions::EXPENSE_HISTORY_EDIT_PREFIX => ExpenseHistoryAction::EDIT,
            CallbackActions::EXPENSE_HISTORY_DELETE_PREFIX => ExpenseHistoryAction::DELETE,
        ] as $prefix => $action) {
            if (str_starts_with($data, $prefix)) {
                try {
                    $expenseId = ExpenseId::fromString(substr($data, strlen($prefix)));
                } catch (InvalidArgumentException) {
                    return null;
                }

                return new ExpenseHistoryCallback($action, expenseId: $expenseId);
            }
        }

        if (str_starts_with($data, CallbackActions::EXPENSE_HISTORY_FILTER_PAGE_PREFIX)) {
            $page = substr($data, strlen(CallbackActions::EXPENSE_HISTORY_FILTER_PAGE_PREFIX));
            if (preg_match('/^(store|category|currency):(\d+)$/', $page, $matches) !== 1) {
                return null;
            }

            return new ExpenseHistoryCallback(
                ExpenseHistoryAction::FILTER_PAGE,
                value: $matches[1],
                page: (int) $matches[2],
            );
        }

        foreach ([
            CallbackActions::EXPENSE_HISTORY_FILTER_STORE_PREFIX => ExpenseHistoryAction::SELECT_STORE,
            CallbackActions::EXPENSE_HISTORY_FILTER_CATEGORY_PREFIX => ExpenseHistoryAction::SELECT_CATEGORY,
            CallbackActions::EXPENSE_HISTORY_FILTER_CURRENCY_PREFIX => ExpenseHistoryAction::SELECT_CURRENCY,
        ] as $prefix => $action) {
            if (str_starts_with($data, $prefix)) {
                $value = substr($data, strlen($prefix));

                return $value === '' ? null : new ExpenseHistoryCallback($action, value: $value);
            }
        }

        return null;
    }
}

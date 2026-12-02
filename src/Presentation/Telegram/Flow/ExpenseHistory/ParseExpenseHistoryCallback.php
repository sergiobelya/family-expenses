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
            if (!str_starts_with($data, $prefix)) {
                continue;
            }

            try {
                $expenseId = ExpenseId::fromString(substr($data, strlen($prefix)));
            } catch (InvalidArgumentException) {
                return null;
            }

            return new ExpenseHistoryCallback($action, expenseId: $expenseId);
        }

        return null;
    }
}

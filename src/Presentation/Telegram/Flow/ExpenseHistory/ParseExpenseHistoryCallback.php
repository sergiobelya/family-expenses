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

        if (!str_starts_with($data, CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX)) {
            return null;
        }

        try {
            $expenseId = ExpenseId::fromString(substr($data, strlen(CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX)));
        } catch (InvalidArgumentException) {
            return null;
        }

        return new ExpenseHistoryCallback(ExpenseHistoryAction::OPEN, expenseId: $expenseId);
    }
}

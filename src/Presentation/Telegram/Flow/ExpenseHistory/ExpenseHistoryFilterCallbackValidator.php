<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

final readonly class ExpenseHistoryFilterCallbackValidator
{
    public function isValid(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryCallback $callback,
        ExpenseHistoryInteractionState $state,
    ): bool {
        if ($update->callbackMessageId === null
            || !$state->isForCard($context->activeFamily->familyId, $context->chatId, $update->callbackMessageId)) {
            return false;
        }

        return match ($callback->action) {
            ExpenseHistoryAction::FILTERS => $state->view === ExpenseHistoryView::PAGE,
            ExpenseHistoryAction::FILTER_BACK => $state->view !== ExpenseHistoryView::PAGE,
            ExpenseHistoryAction::SELECT_STORE => $state->view === ExpenseHistoryView::STORE_SELECTOR
                && $callback->value !== null && $state->hasSelectorOption($callback->value),
            ExpenseHistoryAction::SELECT_CATEGORY => $state->view === ExpenseHistoryView::CATEGORY_SELECTOR
                && $callback->value !== null && $state->hasSelectorOption($callback->value),
            ExpenseHistoryAction::SELECT_CURRENCY => $state->view === ExpenseHistoryView::CURRENCY_SELECTOR
                && $callback->value !== null && $state->hasSelectorOption($callback->value),
            ExpenseHistoryAction::CLEAR_STORE => $state->view === ExpenseHistoryView::STORE_SELECTOR,
            ExpenseHistoryAction::CLEAR_CATEGORY => $state->view === ExpenseHistoryView::CATEGORY_SELECTOR,
            ExpenseHistoryAction::CLEAR_DATE => $state->view === ExpenseHistoryView::DATE_INPUT,
            ExpenseHistoryAction::CLEAR_AMOUNT => $state->view === ExpenseHistoryView::AMOUNT_INPUT,
            ExpenseHistoryAction::FILTER_CURRENCY => $state->view === ExpenseHistoryView::AMOUNT_INPUT
                || ($state->view === ExpenseHistoryView::FILTERS && $state->editingFilters?->hasAmountRange()),
            ExpenseHistoryAction::FILTER_PAGE => $this->isValidPageAction($callback, $state),
            default => $state->view === ExpenseHistoryView::FILTERS,
        };
    }

    private function isValidPageAction(
        ExpenseHistoryCallback $callback,
        ExpenseHistoryInteractionState $state,
    ): bool {
        return $callback->page !== null
            && $callback->page >= 0
            && match ($callback->value) {
                'store' => $state->view === ExpenseHistoryView::STORE_SELECTOR,
                'category' => $state->view === ExpenseHistoryView::CATEGORY_SELECTOR,
                'currency' => $state->view === ExpenseHistoryView::CURRENCY_SELECTOR,
                default => false,
            };
    }
}

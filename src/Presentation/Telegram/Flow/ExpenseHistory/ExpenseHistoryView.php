<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

enum ExpenseHistoryView: string
{
    case PAGE = 'page';
    case FILTERS = 'filters';
    case STORE_SELECTOR = 'store_selector';
    case CATEGORY_SELECTOR = 'category_selector';
    case CURRENCY_SELECTOR = 'currency_selector';
    case DATE_INPUT = 'date_input';
    case AMOUNT_INPUT = 'amount_input';
    case DELETE_CONFIRMATION = 'delete_confirmation';

    public function awaitsTextInput(): bool
    {
        return in_array($this, [self::DATE_INPUT, self::AMOUNT_INPUT], true);
    }
}

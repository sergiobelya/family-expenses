<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

enum ExpenseEditView: string
{
    case EDIT = 'edit';
    case REVIEW = 'review';
    case STORE = 'store';
    case STORE_SEARCH = 'store_search';
    case AMOUNT_MENU = 'amount_menu';
    case AMOUNT_INPUT = 'amount_input';
    case CURRENCY = 'currency';
    case CURRENCY_ALL = 'currency_all';
    case CURRENCY_SEARCH = 'currency_search';
    case CURRENCY_SEARCH_ALL = 'currency_search_all';
    case CATEGORIES = 'categories';
    case CATEGORY = 'category';
    case CATEGORY_SEARCH = 'category_search';
    case ALLOCATION_AMOUNT = 'allocation_amount';
    case DATE = 'date';
    case RATE_INPUT = 'rate_input';

    public function awaitsTextInput(): bool
    {
        return in_array($this, [
            self::STORE_SEARCH,
            self::AMOUNT_INPUT,
            self::CURRENCY_SEARCH,
            self::CURRENCY_SEARCH_ALL,
            self::CATEGORY_SEARCH,
            self::ALLOCATION_AMOUNT,
            self::DATE,
            self::RATE_INPUT,
        ], true);
    }
}

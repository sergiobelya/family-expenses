<?php

namespace App\Presentation\Telegram\Flow\Expense;

enum ExpenseDraftStep: string
{
    case INITIAL = '';
    case STORE = 'store';
    case STORE_SEARCH = 'store_search';
    case AMOUNT = 'amount';
    case CATEGORY = 'category';
    case CATEGORY_SEARCH = 'category_search';
    case CURRENCY_LIST = 'currency_list';
    case CURRENCY_ALL = 'currency_all';
    case CURRENCY_SEARCH = 'currency_search';
    case CURRENCY_SEARCH_ALL = 'currency_search_all';
    case SPLIT = 'split';
    case SPLIT_PICK_CATEGORY = 'split_pick_category';
    case SPLIT_SEARCH = 'split_search';
    case SPLIT_AMOUNT = 'split_amount';
    case REVIEW = 'review';
    case DATE = 'date';
    case RATE = 'rate';
    case CANCEL_CONFIRM = 'cancel_confirm';
    case UNKNOWN = 'unknown';
}

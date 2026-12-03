<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

enum ExpenseHistoryAction: string
{
    case PREVIOUS = 'previous';
    case NEXT = 'next';
    case OPEN = 'open';
    case BACK = 'back';
    case EDIT = 'edit';
    case DELETE = 'delete';
    case DELETE_CONFIRM = 'delete_confirm';
    case DELETE_KEEP = 'delete_keep';
    case FILTERS = 'filters';
    case CLEAR_FILTERS = 'clear_filters';
    case APPLY_FILTERS = 'apply_filters';
    case FILTER_BACK = 'filter_back';
    case FILTER_STORE = 'filter_store';
    case FILTER_CATEGORY = 'filter_category';
    case FILTER_DATE = 'filter_date';
    case FILTER_AMOUNT = 'filter_amount';
    case FILTER_CURRENCY = 'filter_currency';
    case FILTER_CLEAR_ALL = 'filter_clear_all';
    case SELECT_STORE = 'select_store';
    case SELECT_CATEGORY = 'select_category';
    case SELECT_CURRENCY = 'select_currency';
    case CLEAR_STORE = 'clear_store';
    case CLEAR_CATEGORY = 'clear_category';
    case CLEAR_DATE = 'clear_date';
    case CLEAR_AMOUNT = 'clear_amount';
    case FILTER_PAGE = 'filter_page';
}

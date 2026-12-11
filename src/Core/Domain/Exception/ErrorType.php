<?php

namespace App\Core\Domain\Exception;

enum ErrorType: string
{
    case FAMILY_NAME_TOO_SHORT = 'family_name_too_short';
    case FAMILY_NAME_TOO_LONG = 'family_name_too_long';
    case CATALOG_NAME_INVALID = 'catalog_name_invalid';
    case CURRENCY_CODE_UNSUPPORTED = 'currency_code_unsupported';
    case COUNTRY_CODE_INVALID = 'country_code_invalid';
    case TIMEZONE_INVALID = 'timezone_invalid';
    case EXCHANGE_RATE_VALUE_INVALID = 'exchange_rate_value_invalid';
    case MONEY_AMOUNT_NOT_POSITIVE = 'money_amount_not_positive';
    case MONEY_AMOUNT_INVALID_FORMAT = 'money_amount_invalid_format';
    case MONEY_AMOUNT_TOO_PRECISE = 'money_amount_too_precise';
    case MONEY_AMOUNT_TOO_PRECISE_ZERO = 'money_amount_too_precise_zero';
    case MONEY_AMOUNT_TOO_LARGE = 'money_amount_too_large';
    case PURCHASE_DATE_IN_FUTURE = 'purchase_date_in_future';
    case EXPENSE_ALLOCATION_EMPTY = 'expense_allocation_empty';
    case EXPENSE_ALLOCATION_LIMIT_EXCEEDED = 'expense_allocation_limit_exceeded';
    case EXPENSE_ALLOCATION_INVALID_AMOUNT = 'expense_allocation_invalid_amount';
    case EXPENSE_ALLOCATION_DUPLICATE_CATEGORY = 'expense_allocation_duplicate_category';
    case EXPENSE_ALLOCATION_TOTAL_EXCEEDED = 'expense_allocation_total_exceeded';
    case EXPENSE_ALLOCATION_TOTAL_MISMATCH = 'expense_allocation_total_mismatch';
    case EXPENSE_SEARCH_DATE_RANGE_INVALID = 'expense_search_date_range_invalid';
    case EXPENSE_SEARCH_AMOUNT_RANGE_INCOMPLETE = 'expense_search_amount_range_incomplete';
    case EXPENSE_SEARCH_AMOUNT_RANGE_INVALID = 'expense_search_amount_range_invalid';
    case EXPENSE_SEARCH_AMOUNT_CURRENCY_REQUIRED = 'expense_search_amount_currency_required';
}

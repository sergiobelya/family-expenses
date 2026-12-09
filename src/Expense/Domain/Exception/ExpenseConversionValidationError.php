<?php

namespace App\Expense\Domain\Exception;

enum ExpenseConversionValidationError: string
{
    case SAME_CURRENCY = 'same_currency';
    case INVALID_PROVIDER = 'invalid_provider';
    case INVALID_RATE_PROVENANCE = 'invalid_rate_provenance';
    case CONVERTED_AMOUNT_CURRENCY_MISMATCH = 'converted_amount_currency_mismatch';
    case INVALID_VERSION = 'invalid_version';
    case INVALID_SUPERSESSION_TIME = 'invalid_supersession_time';
    case ALREADY_SUPERSEDED = 'already_superseded';
    case REPORTING_CURRENCY_CHANGED = 'reporting_currency_changed';
    case FAMILY_SETTINGS_CHANGED = 'family_settings_changed';
    case RATE_REQUIRED = 'rate_required';
}

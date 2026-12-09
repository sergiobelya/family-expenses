<?php

namespace App\Expense\Application\Draft;

enum ExpenseConversionLookupStatus: string
{
    case NOT_REQUESTED = 'not_requested';
    case LOOKING_UP = 'looking_up';
    case AVAILABLE = 'available';
    case UNAVAILABLE = 'unavailable';
    case TECHNICAL_FAILURE = 'technical_failure';
    case SETTINGS_CHANGED = 'settings_changed';
}

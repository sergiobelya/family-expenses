<?php

namespace App\Reporting\Domain\Exception;

enum ExpenseReportError: string
{
    case INVALID_PERIOD = 'invalid_period';
    case INVALID_PROVIDER_ID = 'invalid_provider_id';
    case INVALID_RATE_CHOICE = 'invalid_rate_choice';
    case REPORT_NOT_EDITABLE = 'report_not_editable';
    case INVALID_STATE_TRANSITION = 'invalid_state_transition';
    case INVALID_RESULT = 'invalid_result';
    case INVALID_EXPENSE_DATA = 'invalid_expense_data';
    case INVALID_ALLOCATION = 'invalid_allocation';
}

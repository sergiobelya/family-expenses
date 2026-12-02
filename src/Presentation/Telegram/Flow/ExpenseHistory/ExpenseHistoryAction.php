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
    case FILTERS = 'filters';
    case CLEAR_FILTERS = 'clear_filters';
}

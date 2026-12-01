<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

enum ExpenseHistoryAction: string
{
    case PREVIOUS = 'previous';
    case NEXT = 'next';
    case OPEN = 'open';
    case FILTERS = 'filters';
    case CLEAR_FILTERS = 'clear_filters';
}

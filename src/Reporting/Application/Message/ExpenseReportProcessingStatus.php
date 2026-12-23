<?php

namespace App\Reporting\Application\Message;

enum ExpenseReportProcessingStatus: string
{
    case GENERATED = 'generated';
    case RATE_UNAVAILABLE = 'rate_unavailable';
    case SETTINGS_CHANGED = 'settings_changed';
    case ACCESS_REVOKED = 'access_revoked';
    case SESSION_EXPIRED = 'session_expired';
    case SESSION_CHANGED = 'session_changed';
}

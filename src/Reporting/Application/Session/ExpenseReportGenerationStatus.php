<?php

namespace App\Reporting\Application\Session;

enum ExpenseReportGenerationStatus: string
{
    case GENERATED = 'generated';
    case RATE_UNAVAILABLE = 'rate_unavailable';
    case ACCESS_REVOKED = 'access_revoked';
    case SETTINGS_CHANGED = 'settings_changed';
    case SESSION_EXPIRED = 'session_expired';
    case SESSION_CHANGED = 'session_changed';
}

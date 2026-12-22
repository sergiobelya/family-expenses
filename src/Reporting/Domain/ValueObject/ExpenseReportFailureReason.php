<?php

namespace App\Reporting\Domain\ValueObject;

enum ExpenseReportFailureReason: string
{
    case PROCESSING_FAILED = 'processing_failed';
    case ACCESS_REVOKED = 'access_revoked';
    case FAMILY_SETTINGS_CHANGED = 'family_settings_changed';
}

<?php

namespace App\Reporting\Domain\ValueObject;

enum ReportRateBasis: string
{
    case SAVED = 'saved';
    case AUTOMATIC_HISTORICAL = 'automatic_historical';
    case CURRENT_RATE_FALLBACK = 'current_rate_fallback';
    case MANUAL_OVERRIDE = 'manual_override';
}

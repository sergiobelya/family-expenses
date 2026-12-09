<?php

namespace App\Currency\Application\RateResolution;

enum ExchangeRateResolutionStatus: string
{
    case RATE_FOUND = 'rate_found';
    case UNAVAILABLE = 'unavailable';
    case CACHE_MISS = 'cache_miss';
    case QUEUED = 'queued';
    case FAILED = 'failed';
    case SETTINGS_CHANGED = 'settings_changed';
    case ACCESS_REVOKED = 'access_revoked';
}

<?php

namespace App\Currency\Application\Cache;

enum ExchangeRateCacheLookupStatus: string
{
    case NOT_CACHED = 'not_cached';
    case RATE_FOUND = 'rate_found';
    case CONFIRMED_MISS = 'confirmed_miss';
}

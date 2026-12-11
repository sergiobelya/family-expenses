<?php

namespace App\Currency\Domain\Exception;

enum ExchangeRateValidationError: string
{
    case INVALID_PROVIDER = 'invalid_provider';
    case INVALID_MISS_EXPIRY = 'invalid_miss_expiry';
}

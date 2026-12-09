<?php

namespace App\Currency\Domain\Exception;

enum ExchangeRateProviderValidationError: string
{
    case UNSUPPORTED_PROVIDER = 'unsupported_provider';
}

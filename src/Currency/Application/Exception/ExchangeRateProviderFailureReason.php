<?php

namespace App\Currency\Application\Exception;

enum ExchangeRateProviderFailureReason: string
{
    case INVALID_PROVIDER = 'invalid_provider';
    case HTTP_ERROR = 'http_error';
    case TRANSPORT_ERROR = 'transport_error';
    case INVALID_RESPONSE = 'invalid_response';
}

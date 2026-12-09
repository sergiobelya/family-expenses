<?php

namespace App\Currency\Domain\Exception;

use InvalidArgumentException;

final class InvalidExchangeRateProviderException extends InvalidArgumentException
{
    public function __construct(public readonly ExchangeRateProviderValidationError $reason)
    {
        parent::__construct('Invalid exchange-rate provider.');
    }
}

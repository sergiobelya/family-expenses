<?php

namespace App\Currency\Domain\Exception;

use InvalidArgumentException;

final class InvalidExchangeRateException extends InvalidArgumentException
{
    public function __construct(public readonly ExchangeRateValidationError $reason)
    {
        parent::__construct('Invalid exchange-rate data: ' . $this->reason->value);
    }
}

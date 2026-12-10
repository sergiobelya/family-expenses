<?php

namespace App\Expense\Domain\Entity;

use App\Currency\Domain\ValueObject\ExchangeRateId;

final class ExpenseCurrencyDomainConsumerFixture
{
    public function __construct(private ExchangeRateId $exchangeRateId) {}

    public function exchangeRateId(): ExchangeRateId
    {
        return $this->exchangeRateId;
    }
}

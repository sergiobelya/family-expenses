<?php

namespace App\Tests\Architecture\Fixtures\Rules\Expense\Domain\Entity;

use App\Currency\Domain\ValueObject\ExchangeRateLookupMissId;

final class ExpenseCurrencyDomainConsumerFixture
{
    public function __construct(private ExchangeRateLookupMissId $exchangeRateLookupMissId) {}

    public function exchangeRateId(): ExchangeRateLookupMissId
    {
        return $this->exchangeRateLookupMissId;
    }
}

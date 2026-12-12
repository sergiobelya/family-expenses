<?php

namespace App\Tests\Architecture\Fixtures\Rules\Expense\Application;

use App\Currency\Application\ReadModel\ExchangeRateReadModel;

final class CurrencyApiConsumerFixture
{
    public function __construct(private ExchangeRateReadModel $rate) {}

    public function rate(): ExchangeRateReadModel
    {
        return $this->rate;
    }
}

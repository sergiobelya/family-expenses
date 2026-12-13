<?php

namespace App\Tests\Architecture\Fixtures\Rules\Expense\Application;

use App\Currency\Application\RateResolution\ExchangeRateResolutionService;

final class CurrencyInternalConsumerFixture
{
    public function __construct(private ExchangeRateResolutionService $service) {}

    public function service(): ExchangeRateResolutionService
    {
        return $this->service;
    }
}

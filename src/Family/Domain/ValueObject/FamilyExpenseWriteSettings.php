<?php

namespace App\Family\Domain\ValueObject;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;

final readonly class FamilyExpenseWriteSettings
{
    public function __construct(
        public CurrencyCode $reportingCurrency,
        public Timezone $timezone,
        public ?ExchangeRateProvider $exchangeRateProvider,
    ) {}
}

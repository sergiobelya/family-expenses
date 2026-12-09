<?php

namespace App\Family\Domain\ValueObject;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;

final readonly class FamilyExpenseWriteSettings
{
    public function __construct(
        public CurrencyCode $reportingCurrency,
        public Timezone $timezone,
        public ?string $exchangeRateProvider,
    ) {}
}

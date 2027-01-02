<?php

namespace App\Expense\Application\Family;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;

final readonly class ExpenseFamilyWriteSettings
{
    public function __construct(
        public CurrencyCode $reportingCurrency,
        public Timezone $timezone,
        public ?string $defaultExchangeRateProvider,
    ) {}
}

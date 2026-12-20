<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use DateTimeImmutable;

interface ExchangeRateResolverInterface
{
    public function resolve(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        Timezone $familyTimezone,
        bool $fetchMissing,
    ): ExchangeRateResolution;
}

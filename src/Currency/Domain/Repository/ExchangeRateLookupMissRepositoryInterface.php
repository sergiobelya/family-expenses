<?php

namespace App\Currency\Domain\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRateLookupMiss;
use DateTimeImmutable;

interface ExchangeRateLookupMissRepositoryInterface
{
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateLookupMiss;

    /**
     * Returns null when a rate retrieved at or after this miss check already exists.
     */
    public function save(ExchangeRateLookupMiss $lookupMiss): ?ExchangeRateLookupMiss;
}

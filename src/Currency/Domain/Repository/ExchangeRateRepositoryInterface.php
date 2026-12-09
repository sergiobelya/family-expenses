<?php

namespace App\Currency\Domain\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRate;
use DateTimeImmutable;

interface ExchangeRateRepositoryInterface
{
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRate;

    /**
     * Stores or replaces the exact lookup and removes its negative-cache entry atomically.
     */
    public function save(ExchangeRate $exchangeRate): ExchangeRate;
}

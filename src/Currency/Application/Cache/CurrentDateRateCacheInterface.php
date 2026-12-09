<?php

namespace App\Currency\Application\Cache;

use App\Core\Domain\ValueObject\CurrencyCode;
use DateTimeImmutable;

interface CurrentDateRateCacheInterface
{
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateCacheLookup;

    public function save(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        ExchangeRateCacheLookup $lookup,
        DateTimeImmutable $versionAt,
        DateTimeImmutable $observedAt,
        int $ttlSeconds,
    ): void;
}

<?php

namespace App\Tests\Unit\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Cache\CurrentDateRateCacheInterface;
use App\Currency\Application\Cache\ExchangeRateCacheLookup;
use DateTimeImmutable;

final class InMemoryCurrentDateRateCache implements CurrentDateRateCacheInterface
{
    /** @var array<string, ExchangeRateCacheLookup> */
    private array $entries = [];

    #[\Override]
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateCacheLookup {
        return $this->entries[$this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider)] ?? null;
    }

    #[\Override]
    public function save(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        ExchangeRateCacheLookup $lookup,
        DateTimeImmutable $observedAt,
        int $ttlSeconds,
    ): void {
        $this->entries[$this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider)] = $lookup;
    }

    private function key(CurrencyCode $source, CurrencyCode $target, DateTimeImmutable $date, ?string $provider): string
    {
        return serialize([$source, $target, $date->format('Y-m-d'), $provider]);
    }
}

<?php

namespace App\Tests\Unit\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRateLookupMiss;
use App\Currency\Domain\Repository\ExchangeRateLookupMissRepositoryInterface;
use DateTimeImmutable;

final class InMemoryExchangeRateLookupMissRepository implements ExchangeRateLookupMissRepositoryInterface
{
    /** @var array<string, ExchangeRateLookupMiss> */
    public array $entries = [];

    #[\Override]
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateLookupMiss {
        return $this->entries[$this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider)] ?? null;
    }

    #[\Override]
    public function save(ExchangeRateLookupMiss $lookupMiss): ExchangeRateLookupMiss
    {
        $this->entries[$this->key(
            $lookupMiss->getSourceCurrency(),
            $lookupMiss->getTargetCurrency(),
            $lookupMiss->getRequestedRateDate(),
            $lookupMiss->getRequestedProvider(),
        )] = $lookupMiss;

        return $lookupMiss;
    }

    private function key(CurrencyCode $source, CurrencyCode $target, DateTimeImmutable $date, ?string $provider): string
    {
        return serialize([$source, $target, $date->format('Y-m-d'), $provider]);
    }
}

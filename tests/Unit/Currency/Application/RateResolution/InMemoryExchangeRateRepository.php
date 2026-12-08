<?php

namespace App\Tests\Unit\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\Repository\ExchangeRateRepositoryInterface;
use DateTimeImmutable;

final class InMemoryExchangeRateRepository implements ExchangeRateRepositoryInterface
{
    /** @var array<string, ExchangeRate> */
    public array $entries = [];

    #[\Override]
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRate {
        return $this->entries[$this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider)] ?? null;
    }

    #[\Override]
    public function save(ExchangeRate $exchangeRate): ExchangeRate
    {
        $this->entries[$this->key(
            $exchangeRate->getSourceCurrency(),
            $exchangeRate->getTargetCurrency(),
            $exchangeRate->getRequestedRateDate(),
            $exchangeRate->getRequestedProvider(),
        )] = $exchangeRate;

        return $exchangeRate;
    }

    private function key(CurrencyCode $source, CurrencyCode $target, DateTimeImmutable $date, ?string $provider): string
    {
        return serialize([$source, $target, $date->format('Y-m-d'), $provider]);
    }
}

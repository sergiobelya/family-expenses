<?php

namespace App\Currency\Application\Cache;

use App\Currency\Domain\Entity\ExchangeRate;

final readonly class ExchangeRateCacheLookup
{
    private function __construct(
        public ExchangeRateCacheLookupStatus $status,
        public ?ExchangeRate $rate,
    ) {}

    public static function notCached(): self
    {
        return new self(ExchangeRateCacheLookupStatus::NOT_CACHED, null);
    }

    public static function rateFound(ExchangeRate $rate): self
    {
        return new self(ExchangeRateCacheLookupStatus::RATE_FOUND, $rate);
    }

    public static function confirmedMiss(): self
    {
        return new self(ExchangeRateCacheLookupStatus::CONFIRMED_MISS, null);
    }

    public function isCacheable(): bool
    {
        return $this->status !== ExchangeRateCacheLookupStatus::NOT_CACHED
            && ($this->status !== ExchangeRateCacheLookupStatus::RATE_FOUND || $this->rate !== null);
    }
}

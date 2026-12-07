<?php

namespace App\Currency\Application\Provider;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\ValueObject\ExchangeRateMethod;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use DateTimeImmutable;

final readonly class ExchangeRateQuote
{
    public function __construct(
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public ExchangeRateValue $rate,
        public DateTimeImmutable $rateDate,
        public string $provider,
        public ?DateTimeImmutable $publishedAt = null,
        public ?ExchangeRateMethod $method = null,
    ) {}
}

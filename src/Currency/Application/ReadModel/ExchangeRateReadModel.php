<?php

namespace App\Currency\Application\ReadModel;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateId;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Domain\Entity\ExchangeRate;
use DateTimeImmutable;

final readonly class ExchangeRateReadModel
{
    public function __construct(
        public ExchangeRateId $id,
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public ExchangeRateValue $value,
        public DateTimeImmutable $requestedRateDate,
        public DateTimeImmutable $rateDate,
        public ?string $method,
        public string $provider,
    ) {}

    public static function fromExchangeRate(ExchangeRate $exchangeRate): self
    {
        return new self(
            id: $exchangeRate->getId(),
            sourceCurrency: $exchangeRate->getSourceCurrency(),
            targetCurrency: $exchangeRate->getTargetCurrency(),
            value: $exchangeRate->getRate(),
            requestedRateDate: $exchangeRate->getRequestedRateDate(),
            rateDate: $exchangeRate->getRateDate(),
            method: $exchangeRate->getMethod()?->value,
            provider: $exchangeRate->getProvider(),
        );
    }

    public static function fromResolution(ExchangeRateResolution $resolution): ?self
    {
        return $resolution->rate === null ? null : self::fromExchangeRate($resolution->rate);
    }
}

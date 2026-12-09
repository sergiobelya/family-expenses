<?php

namespace App\Currency\Domain\Entity;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Exception\ExchangeRateValidationError;
use App\Currency\Domain\Exception\InvalidExchangeRateException;
use App\Currency\Domain\ValueObject\ExchangeRateId;
use App\Currency\Domain\ValueObject\ExchangeRateMethod;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use DateTimeImmutable;

final class ExchangeRate
{
    private function __construct(
        private ExchangeRateId $id,
        private CurrencyCode $sourceCurrency,
        private CurrencyCode $targetCurrency,
        private ExchangeRateValue $rate,
        private DateTimeImmutable $requestedRateDate,
        private DateTimeImmutable $rateDate,
        private ?DateTimeImmutable $publishedAt,
        private ?string $requestedProvider,
        private string $provider,
        private DateTimeImmutable $retrievedAt,
        private ?ExchangeRateMethod $method,
    ) {}

    public static function create(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        ExchangeRateValue $rate,
        DateTimeImmutable $requestedRateDate,
        DateTimeImmutable $rateDate,
        ?DateTimeImmutable $publishedAt,
        ?string $requestedProvider,
        string $provider,
        DateTimeImmutable $retrievedAt,
        ?ExchangeRateMethod $method = null,
        ?ExchangeRateId $id = null,
    ): self {
        if (
            trim($provider) === ''
            || strlen($provider) > 100
            || ($requestedProvider !== null && trim($requestedProvider) === '')
            || ($requestedProvider !== null && strlen($requestedProvider) > 100)
        ) {
            throw new InvalidExchangeRateException(ExchangeRateValidationError::INVALID_PROVIDER);
        }

        return new self(
            id: $id ?? ExchangeRateId::generate(),
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            rate: $rate,
            requestedRateDate: $requestedRateDate->setTime(0, 0),
            rateDate: $rateDate->setTime(0, 0),
            publishedAt: $publishedAt,
            requestedProvider: $requestedProvider,
            provider: $provider,
            retrievedAt: $retrievedAt,
            method: $method,
        );
    }

    public function getId(): ExchangeRateId
    {
        return $this->id;
    }

    public function getSourceCurrency(): CurrencyCode
    {
        return $this->sourceCurrency;
    }

    public function getTargetCurrency(): CurrencyCode
    {
        return $this->targetCurrency;
    }

    public function getRate(): ExchangeRateValue
    {
        return $this->rate;
    }

    public function getRequestedRateDate(): DateTimeImmutable
    {
        return $this->requestedRateDate;
    }

    public function getRateDate(): DateTimeImmutable
    {
        return $this->rateDate;
    }

    public function getPublishedAt(): ?DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getRequestedProvider(): ?string
    {
        return $this->requestedProvider;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getRetrievedAt(): DateTimeImmutable
    {
        return $this->retrievedAt;
    }

    public function getMethod(): ?ExchangeRateMethod
    {
        return $this->method;
    }
}

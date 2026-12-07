<?php

namespace App\Currency\Domain\Entity;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Exception\ExchangeRateValidationError;
use App\Currency\Domain\Exception\InvalidExchangeRateException;
use App\Currency\Domain\ValueObject\ExchangeRateLookupMissId;
use DateTimeImmutable;

final class ExchangeRateLookupMiss
{
    private function __construct(
        private ExchangeRateLookupMissId $id,
        private ?string $requestedProvider,
        private CurrencyCode $sourceCurrency,
        private CurrencyCode $targetCurrency,
        private DateTimeImmutable $requestedRateDate,
        private DateTimeImmutable $checkedAt,
        private DateTimeImmutable $expiresAt,
    ) {}

    public static function create(
        ?string $requestedProvider,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        DateTimeImmutable $checkedAt,
        DateTimeImmutable $expiresAt,
        ?ExchangeRateLookupMissId $id = null,
    ): self {
        if (
            ($requestedProvider !== null && trim($requestedProvider) === '')
            || ($requestedProvider !== null && strlen($requestedProvider) > 100)
        ) {
            throw new InvalidExchangeRateException(ExchangeRateValidationError::INVALID_PROVIDER);
        }
        if ($expiresAt <= $checkedAt) {
            throw new InvalidExchangeRateException(ExchangeRateValidationError::INVALID_MISS_EXPIRY);
        }

        return new self(
            id: $id ?? ExchangeRateLookupMissId::generate(),
            requestedProvider: $requestedProvider,
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            requestedRateDate: $requestedRateDate->setTime(0, 0),
            checkedAt: $checkedAt,
            expiresAt: $expiresAt,
        );
    }

    public function getId(): ExchangeRateLookupMissId
    {
        return $this->id;
    }

    public function getRequestedProvider(): ?string
    {
        return $this->requestedProvider;
    }

    public function getSourceCurrency(): CurrencyCode
    {
        return $this->sourceCurrency;
    }

    public function getTargetCurrency(): CurrencyCode
    {
        return $this->targetCurrency;
    }

    public function getRequestedRateDate(): DateTimeImmutable
    {
        return $this->requestedRateDate;
    }

    public function getCheckedAt(): DateTimeImmutable
    {
        return $this->checkedAt;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }
}

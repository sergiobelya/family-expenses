<?php

namespace App\Expense\Application;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateId;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ExpenseConversionSnapshot
{
    public function __construct(
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public ExchangeRateValue $rateUsed,
        public DateTimeImmutable $requestedRateDate,
        public DateTimeImmutable $rateDate,
        public ?ExchangeRateId $exchangeRateId,
        public ?string $provider,
        public ?string $requestedProvider,
        public bool $providerFallbackUsed,
        public ExpenseConversionRateType $rateType,
    ) {
        if ($sourceCurrency->equals($targetCurrency)) {
            throw new InvalidArgumentException('An expense conversion requires distinct currencies.');
        }
        if (
            ($rateType === ExpenseConversionRateType::AUTOMATIC && ($provider === null || $requestedProvider === null))
            || ($rateType === ExpenseConversionRateType::MANUAL && (
                $exchangeRateId !== null
                || $provider !== null
                || $requestedProvider !== null
                || $providerFallbackUsed
            ))
        ) {
            throw new InvalidArgumentException('Expense conversion snapshot has invalid rate provenance.');
        }
    }

    public static function automatic(
        ExchangeRate $rate,
        DateTimeImmutable $requestedRateDate,
        string $requestedProvider,
        bool $providerFallbackUsed,
        bool $persistedRate,
    ): self {
        return new self(
            sourceCurrency: $rate->getSourceCurrency(),
            targetCurrency: $rate->getTargetCurrency(),
            rateUsed: $rate->getRate(),
            requestedRateDate: $requestedRateDate,
            rateDate: $rate->getRateDate(),
            exchangeRateId: $persistedRate ? $rate->getId() : null,
            provider: $rate->getProvider(),
            requestedProvider: $requestedProvider,
            providerFallbackUsed: $providerFallbackUsed,
            rateType: ExpenseConversionRateType::AUTOMATIC,
        );
    }

    public static function manual(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        ExchangeRateValue $rate,
        DateTimeImmutable $purchaseDate,
    ): self {
        return new self(
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            rateUsed: $rate,
            requestedRateDate: $purchaseDate,
            rateDate: $purchaseDate,
            exchangeRateId: null,
            provider: null,
            requestedProvider: null,
            providerFallbackUsed: false,
            rateType: ExpenseConversionRateType::MANUAL,
        );
    }

    /** @return array<string, string|bool|null> */
    public function toArray(): array
    {
        return [
            'source_currency' => (string) $this->sourceCurrency,
            'target_currency' => (string) $this->targetCurrency,
            'rate_used' => (string) $this->rateUsed,
            'requested_rate_date' => $this->requestedRateDate->format('Y-m-d'),
            'rate_date' => $this->rateDate->format('Y-m-d'),
            'exchange_rate_id' => $this->exchangeRateId === null ? null : (string) $this->exchangeRateId,
            'provider' => $this->provider,
            'requested_provider' => $this->requestedProvider,
            'provider_fallback_used' => $this->providerFallbackUsed,
            'rate_type' => $this->rateType->value,
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $rateType = is_string($payload['rate_type'] ?? null)
            ? ExpenseConversionRateType::tryFrom($payload['rate_type'])
            : null;
        if ($rateType === null || !is_bool($payload['provider_fallback_used'] ?? null)) {
            throw new InvalidArgumentException('Invalid expense conversion snapshot.');
        }

        $exchangeRateId = $payload['exchange_rate_id'] ?? null;
        $provider = $payload['provider'] ?? null;
        $requestedProvider = $payload['requested_provider'] ?? null;
        if (
            ($exchangeRateId !== null && !is_string($exchangeRateId))
            || ($provider !== null && !is_string($provider))
            || ($requestedProvider !== null && !is_string($requestedProvider))
        ) {
            throw new InvalidArgumentException('Invalid expense conversion snapshot.');
        }

        return new self(
            sourceCurrency: CurrencyCode::fromString(self::requiredString($payload, 'source_currency')),
            targetCurrency: CurrencyCode::fromString(self::requiredString($payload, 'target_currency')),
            rateUsed: ExchangeRateValue::fromString(self::requiredString($payload, 'rate_used')),
            requestedRateDate: self::requiredDate($payload, 'requested_rate_date'),
            rateDate: self::requiredDate($payload, 'rate_date'),
            exchangeRateId: $exchangeRateId === null ? null : ExchangeRateId::fromString($exchangeRateId),
            provider: $provider,
            requestedProvider: $requestedProvider,
            providerFallbackUsed: $payload['provider_fallback_used'],
            rateType: $rateType,
        );
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid expense conversion snapshot.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function requiredDate(array $payload, string $key): DateTimeImmutable
    {
        $value = self::requiredString($payload, $key);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid expense conversion date.');
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Invalid expense conversion date.');
        }

        return $date;
    }
}

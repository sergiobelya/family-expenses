<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateId;
use App\Currency\Domain\ValueObject\ExchangeRateMethod;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

final readonly class ExchangeRateResolution
{
    private function __construct(
        public ExchangeRateResolutionStatus $status,
        public DateTimeImmutable $requestedRateDate,
        public ?ExchangeRate $rate = null,
        public bool $providerFallbackUsed = false,
        public bool $previousDayFallbackUsed = false,
        public ?CommandExecution $execution = null,
    ) {}

    public static function rateFound(
        DateTimeImmutable $requestedRateDate,
        ExchangeRate $rate,
        bool $providerFallbackUsed,
        bool $previousDayFallbackUsed,
    ): self {
        return new self(
            ExchangeRateResolutionStatus::RATE_FOUND,
            $requestedRateDate,
            $rate,
            $providerFallbackUsed,
            $previousDayFallbackUsed,
        );
    }

    public static function unavailable(DateTimeImmutable $requestedRateDate): self
    {
        return new self(ExchangeRateResolutionStatus::UNAVAILABLE, $requestedRateDate);
    }

    public static function cacheMiss(DateTimeImmutable $requestedRateDate): self
    {
        return new self(ExchangeRateResolutionStatus::CACHE_MISS, $requestedRateDate);
    }

    public static function queued(DateTimeImmutable $requestedRateDate, CommandExecution $execution): self
    {
        return new self(ExchangeRateResolutionStatus::QUEUED, $requestedRateDate, execution: $execution);
    }

    public static function failed(DateTimeImmutable $requestedRateDate, CommandExecution $execution): self
    {
        return new self(ExchangeRateResolutionStatus::FAILED, $requestedRateDate, execution: $execution);
    }

    public static function settingsChanged(DateTimeImmutable $requestedRateDate): self
    {
        return new self(ExchangeRateResolutionStatus::SETTINGS_CHANGED, $requestedRateDate);
    }

    public static function accessRevoked(DateTimeImmutable $requestedRateDate): self
    {
        return new self(ExchangeRateResolutionStatus::ACCESS_REVOKED, $requestedRateDate);
    }

    /** @return array<string, mixed> */
    public function toOutcomePayload(): array
    {
        if (in_array(
            $this->status,
            [ExchangeRateResolutionStatus::CACHE_MISS, ExchangeRateResolutionStatus::QUEUED, ExchangeRateResolutionStatus::FAILED],
            true,
        )) {
            throw new LogicException('Only a completed rate resolution can be stored as an outcome.');
        }

        return [
            'status' => $this->status->value,
            'requested_rate_date' => $this->requestedRateDate->format('Y-m-d'),
            'provider_fallback_used' => $this->providerFallbackUsed,
            'previous_day_fallback_used' => $this->previousDayFallbackUsed,
            'rate' => $this->rate === null ? null : $this->ratePayload($this->rate),
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromOutcomePayload(array $payload): self
    {
        $status = is_string($payload['status'] ?? null)
            ? ExchangeRateResolutionStatus::tryFrom($payload['status'])
            : null;
        $requestedRateDate = self::parseDate($payload['requested_rate_date'] ?? null);
        $ratePayload = $payload['rate'] ?? null;

        if (
            $status === null
            || in_array(
                $status,
                [ExchangeRateResolutionStatus::CACHE_MISS, ExchangeRateResolutionStatus::QUEUED, ExchangeRateResolutionStatus::FAILED],
                true,
            )
            || $requestedRateDate === null
            || !is_bool($payload['provider_fallback_used'] ?? null)
            || !is_bool($payload['previous_day_fallback_used'] ?? null)
            || ($ratePayload !== null && !is_array($ratePayload))
            || ($status === ExchangeRateResolutionStatus::RATE_FOUND && !is_array($ratePayload))
            || ($status !== ExchangeRateResolutionStatus::RATE_FOUND && $ratePayload !== null)
        ) {
            throw new InvalidArgumentException('Invalid exchange-rate resolution outcome.');
        }

        $rate = is_array($ratePayload) ? self::rateFromPayload($ratePayload) : null;

        return new self(
            $status,
            $requestedRateDate,
            $rate,
            $payload['provider_fallback_used'],
            $payload['previous_day_fallback_used'],
        );
    }

    /** @return array<string, string|null> */
    private function ratePayload(ExchangeRate $rate): array
    {
        return [
            'id' => (string) $rate->getId(),
            'source_currency' => (string) $rate->getSourceCurrency(),
            'target_currency' => (string) $rate->getTargetCurrency(),
            'rate' => (string) $rate->getRate(),
            'requested_rate_date' => $rate->getRequestedRateDate()->format('Y-m-d'),
            'rate_date' => $rate->getRateDate()->format('Y-m-d'),
            'published_at' => $rate->getPublishedAt()?->format(DateTimeInterface::ATOM),
            'requested_provider' => $rate->getRequestedProvider(),
            'provider' => $rate->getProvider(),
            'retrieved_at' => $rate->getRetrievedAt()->format(DateTimeInterface::ATOM),
            'method' => $rate->getMethod()?->value,
        ];
    }

    /** @param array<string, mixed> $payload */
    private static function rateFromPayload(array $payload): ExchangeRate
    {
        $method = self::optionalString($payload, 'method');
        if ($method !== null && ExchangeRateMethod::tryFrom($method) === null) {
            throw new InvalidArgumentException('Invalid exchange-rate data in command outcome.');
        }

        return ExchangeRate::create(
            sourceCurrency: CurrencyCode::fromString(self::requiredString($payload, 'source_currency')),
            targetCurrency: CurrencyCode::fromString(self::requiredString($payload, 'target_currency')),
            rate: ExchangeRateValue::fromString(self::requiredString($payload, 'rate')),
            requestedRateDate: self::requiredDate($payload, 'requested_rate_date'),
            rateDate: self::requiredDate($payload, 'rate_date'),
            publishedAt: self::optionalDateTime($payload, 'published_at'),
            requestedProvider: self::optionalString($payload, 'requested_provider'),
            provider: self::requiredString($payload, 'provider'),
            retrievedAt: self::requiredDateTime($payload, 'retrieved_at'),
            method: $method === null ? null : ExchangeRateMethod::from($method),
            id: ExchangeRateId::fromString(self::requiredString($payload, 'id')),
        );
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $field): string
    {
        $value = $payload[$field] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid exchange-rate data in command outcome.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function optionalString(array $payload, string $field): ?string
    {
        $value = $payload[$field] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException('Invalid exchange-rate data in command outcome.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function requiredDate(array $payload, string $field): DateTimeImmutable
    {
        return self::parseDate(self::requiredString($payload, $field))
            ?? throw new InvalidArgumentException('Invalid exchange-rate date in command outcome.');
    }

    /** @param array<string, mixed> $payload */
    private static function optionalDateTime(array $payload, string $field): ?DateTimeImmutable
    {
        $value = self::optionalString($payload, $field);
        if ($value === null) {
            return null;
        }

        return self::parseDateTime($value)
            ?? throw new InvalidArgumentException('Invalid exchange-rate timestamp in command outcome.');
    }

    /** @param array<string, mixed> $payload */
    private static function requiredDateTime(array $payload, string $field): DateTimeImmutable
    {
        return self::optionalDateTime($payload, $field)
            ?? throw new InvalidArgumentException('Invalid exchange-rate timestamp in command outcome.');
    }

    private static function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value) !== 1) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private static function parseDateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}

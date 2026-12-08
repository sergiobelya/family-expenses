<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\Cache\ExchangeRateCacheLifecycle;
use App\Currency\Application\Cache\ExchangeRateCacheLookupStatus;
use App\Currency\Application\Exception\ExchangeRateProviderException;
use App\Currency\Application\Exception\ExchangeRateProviderFailureReason;
use App\Currency\Application\Provider\ExchangeRateProviderInterface;
use App\Currency\Application\Provider\ExchangeRateQuote;
use App\Currency\Domain\Entity\ExchangeRate;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Psr\Clock\ClockInterface;

final readonly class ExchangeRateResolver
{
    public function __construct(
        private ExchangeRateCacheLifecycle $cacheLifecycle,
        private ExchangeRateProviderInterface $provider,
        private ClockInterface $clock,
    ) {}

    public function resolve(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        string $requestedProvider,
        Timezone $familyTimezone,
        bool $fetchMissing,
    ): ExchangeRateResolution {
        $requestedDate = $this->calendarDate($requestedRateDate);
        $now = $this->clock->now();
        $today = $this->familyDate($now, $familyTimezone);
        $this->assertValidRequest($sourceCurrency, $targetCurrency, $requestedDate, $today);

        foreach ([$requestedDate, $requestedDate->modify('-1 day')] as $dateIndex => $lookupDate) {
            $resolution = $this->resolveDate(
                $sourceCurrency,
                $targetCurrency,
                $requestedDate,
                $lookupDate,
                $requestedProvider,
                $familyTimezone,
                $dateIndex > 0,
                $fetchMissing,
            );
            if ($resolution !== null) {
                return $resolution;
            }
        }

        return ExchangeRateResolution::unavailable($requestedDate);
    }

    private function assertValidRequest(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedDate,
        DateTimeImmutable $today,
    ): void {
        if ($sourceCurrency->equals($targetCurrency)) {
            throw new InvalidArgumentException('An exchange rate is not needed for identical currencies.');
        }
        if ($requestedDate > $today) {
            throw new InvalidArgumentException('A future exchange rate cannot be requested.');
        }
    }

    private function resolveDate(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedDate,
        DateTimeImmutable $lookupDate,
        string $requestedProvider,
        Timezone $familyTimezone,
        bool $previousDayFallbackUsed,
        bool $fetchMissing,
    ): ?ExchangeRateResolution {
        foreach ([$requestedProvider, null] as $requestedProviderScope) {
            $resolution = $this->resolveScope(
                $sourceCurrency,
                $targetCurrency,
                $requestedDate,
                $lookupDate,
                $requestedProviderScope,
                $familyTimezone,
                $previousDayFallbackUsed,
                $fetchMissing,
            );
            if ($resolution !== null) {
                return $resolution;
            }
        }

        return null;
    }

    private function resolveScope(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedDate,
        DateTimeImmutable $lookupDate,
        ?string $requestedProviderScope,
        Timezone $familyTimezone,
        bool $previousDayFallbackUsed,
        bool $fetchMissing,
    ): ?ExchangeRateResolution {
        $now = $this->clock->now();
        $today = $this->familyDate($now, $familyTimezone);
        $cached = $this->cacheLifecycle->lookup(
            $sourceCurrency,
            $targetCurrency,
            $lookupDate,
            $requestedProviderScope,
            $today,
            $now,
        );

        if ($cached->status === ExchangeRateCacheLookupStatus::RATE_FOUND) {
            return ExchangeRateResolution::rateFound(
                $requestedDate,
                $cached->rate ?? throw new LogicException('Cached rate result has no rate.'),
                $requestedProviderScope === null,
                $previousDayFallbackUsed,
            );
        }
        if ($cached->status === ExchangeRateCacheLookupStatus::CONFIRMED_MISS) {
            return null;
        }
        if (!$fetchMissing) {
            return ExchangeRateResolution::cacheMiss($requestedDate);
        }

        return $this->fetchAndCache(
            $sourceCurrency,
            $targetCurrency,
            $requestedDate,
            $lookupDate,
            $requestedProviderScope,
            $familyTimezone,
            $previousDayFallbackUsed,
            $today,
        );
    }

    private function fetchAndCache(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedDate,
        DateTimeImmutable $lookupDate,
        ?string $requestedProviderScope,
        Timezone $familyTimezone,
        bool $previousDayFallbackUsed,
        DateTimeImmutable $today,
    ): ?ExchangeRateResolution {
        $quote = $this->provider->fetchRate(
            $sourceCurrency,
            $targetCurrency,
            $lookupDate == $today ? null : $lookupDate,
            $requestedProviderScope,
        );
        $retrievedAt = $this->clock->now();
        $retrievedToday = $this->familyDate($retrievedAt, $familyTimezone);

        if ($quote === null) {
            $this->cacheConfirmedMiss(
                $sourceCurrency,
                $targetCurrency,
                $lookupDate,
                $requestedProviderScope,
                $retrievedAt,
                $retrievedToday,
            );

            return null;
        }

        $this->validateQuote($quote, $sourceCurrency, $targetCurrency, $lookupDate);
        $rate = $this->createRate($quote, $lookupDate, $requestedProviderScope, $retrievedAt);
        $rate = $this->cacheLifecycle->cacheRate($rate, $retrievedToday);

        return ExchangeRateResolution::rateFound(
            $requestedDate,
            $rate,
            $requestedProviderScope === null,
            $previousDayFallbackUsed,
        );
    }

    private function validateQuote(
        ExchangeRateQuote $quote,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedDate,
    ): void {
        if (
            !$quote->sourceCurrency->equals($sourceCurrency)
            || !$quote->targetCurrency->equals($targetCurrency)
            || $this->calendarDate($quote->rateDate) > $requestedDate
        ) {
            throw new ExchangeRateProviderException(ExchangeRateProviderFailureReason::INVALID_RESPONSE);
        }
    }

    private function createRate(
        ExchangeRateQuote $quote,
        DateTimeImmutable $lookupDate,
        ?string $requestedProviderScope,
        DateTimeImmutable $retrievedAt,
    ): ExchangeRate {
        return ExchangeRate::create(
            sourceCurrency: $quote->sourceCurrency,
            targetCurrency: $quote->targetCurrency,
            rate: $quote->rate,
            requestedRateDate: $lookupDate,
            rateDate: $quote->rateDate,
            publishedAt: $quote->publishedAt,
            requestedProvider: $requestedProviderScope,
            provider: $quote->provider,
            retrievedAt: $retrievedAt,
            method: $quote->method,
        );
    }

    private function familyDate(DateTimeImmutable $now, Timezone $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable(
            $now->setTimezone($timezone->toDateTimeZone())->format('Y-m-d'),
            new DateTimeZone('UTC'),
        );
    }

    private function calendarDate(DateTimeImmutable $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date->format('Y-m-d'), new DateTimeZone('UTC'));
    }

    private function cacheConfirmedMiss(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $lookupDate,
        ?string $requestedProviderScope,
        DateTimeImmutable $retrievedAt,
        DateTimeImmutable $retrievedToday,
    ): void {
        $this->cacheLifecycle->cacheConfirmedMiss(
            $sourceCurrency,
            $targetCurrency,
            $lookupDate,
            $requestedProviderScope,
            $retrievedAt,
            $retrievedToday,
        );
    }
}

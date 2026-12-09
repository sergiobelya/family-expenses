<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\Cache\ExchangeRateCacheLifecycle;
use App\Currency\Application\Cache\ExchangeRateCacheLookup;
use App\Currency\Application\Cache\ExchangeRateCacheLookupStatus;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final readonly class CurrentDateExchangeRateResolutionCache
{
    public function __construct(private ExchangeRateCacheLifecycle $cacheLifecycle) {}

    public function find(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedDate,
        ?string $requestedProvider,
        DateTimeImmutable $today,
    ): ?ExchangeRateResolution {
        $cached = $this->cacheLifecycle->lookupCurrentDateResolution(
            $sourceCurrency,
            $targetCurrency,
            $requestedDate,
            $requestedProvider,
            $today,
        );
        if ($cached === null) {
            return null;
        }

        return $this->toResolution($requestedDate, $cached);
    }

    public function save(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedDate,
        ?string $requestedProvider,
        Timezone $familyTimezone,
        DateTimeImmutable $versionAt,
        DateTimeImmutable $observedAt,
        ExchangeRateResolution $resolution,
    ): ExchangeRateResolution {
        $cached = $this->toCacheLookup($resolution);
        if ($cached === null) {
            return $resolution;
        }

        $this->cacheLifecycle->cacheCurrentDateResolution(
            $sourceCurrency,
            $targetCurrency,
            $requestedDate,
            $requestedProvider,
            $cached,
            $versionAt,
            $observedAt,
            $this->familyDate($observedAt, $familyTimezone),
        );

        return $resolution;
    }

    private function toResolution(DateTimeImmutable $requestedDate, ExchangeRateCacheLookup $cached): ExchangeRateResolution
    {
        if ($cached->status !== ExchangeRateCacheLookupStatus::RATE_FOUND) {
            return ExchangeRateResolution::unavailable($requestedDate);
        }

        return ExchangeRateResolution::rateFound(
            $requestedDate,
            $cached->rate ?? throw new LogicException('Cached completed resolution has no rate.'),
            $cached->providerFallbackUsed,
            $cached->previousDayFallbackUsed,
        );
    }

    private function toCacheLookup(ExchangeRateResolution $resolution): ?ExchangeRateCacheLookup
    {
        return match ($resolution->status) {
            ExchangeRateResolutionStatus::RATE_FOUND => ExchangeRateCacheLookup::completedRateFound(
                $resolution->rate ?? throw new LogicException('Completed rate resolution has no rate.'),
                $resolution->providerFallbackUsed,
                $resolution->previousDayFallbackUsed,
            ),
            ExchangeRateResolutionStatus::UNAVAILABLE => ExchangeRateCacheLookup::completedMiss(),
            default => null,
        };
    }

    private function familyDate(DateTimeImmutable $now, Timezone $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable(
            $now->setTimezone($timezone->toDateTimeZone())->format('Y-m-d'),
            new DateTimeZone('UTC'),
        );
    }
}

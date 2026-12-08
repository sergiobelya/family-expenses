<?php

namespace App\Currency\Application\Cache;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\Entity\ExchangeRateLookupMiss;
use App\Currency\Domain\Repository\ExchangeRateLookupMissRepositoryInterface;
use App\Currency\Domain\Repository\ExchangeRateRepositoryInterface;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ExchangeRateCacheLifecycle
{
    public function __construct(
        private ExchangeRateRepositoryInterface $exchangeRates,
        private ExchangeRateLookupMissRepositoryInterface $lookupMisses,
        private CurrentDateRateCacheInterface $currentDateCache,
        private int $currentDateTtlSeconds,
        private int $recentRateTtlSeconds,
        private int $monthlyRateTtlSeconds,
        private int $recentMissTtlSeconds,
    ) {
        if (
            $currentDateTtlSeconds < 1
            || $recentRateTtlSeconds < 1
            || $monthlyRateTtlSeconds < 1
            || $recentMissTtlSeconds < 1
        ) {
            throw new InvalidArgumentException('Exchange-rate cache TTLs must be positive.');
        }
    }

    public function lookupCurrentDateResolution(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        DateTimeImmutable $currentFamilyDate,
    ): ?ExchangeRateCacheLookup {
        $requestedDate = $this->calendarDate($requestedRateDate);
        if ($requestedDate != $this->calendarDate($currentFamilyDate)) {
            return null;
        }

        $lookup = $this->currentDateCache->findByLookup(
            $sourceCurrency,
            $targetCurrency,
            $requestedDate,
            $requestedProvider,
        );

        return $lookup?->completeResolution ? $lookup : null;
    }

    public function cacheCurrentDateResolution(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        ExchangeRateCacheLookup $lookup,
        DateTimeImmutable $versionAt,
        DateTimeImmutable $observedAt,
        DateTimeImmutable $currentFamilyDate,
    ): void {
        if (!$lookup->completeResolution || !$lookup->isCacheable()) {
            throw new InvalidArgumentException('A completed current-date resolution is required.');
        }

        $requestedDate = $this->calendarDate($requestedRateDate);
        if ($requestedDate != $this->calendarDate($currentFamilyDate)) {
            return;
        }

        $this->currentDateCache->save(
            $sourceCurrency,
            $targetCurrency,
            $requestedDate,
            $requestedProvider,
            $lookup,
            $versionAt,
            $observedAt,
            $this->currentDateTtlSeconds,
        );
    }

    public function lookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        DateTimeImmutable $currentFamilyDate,
        DateTimeImmutable $now,
    ): ExchangeRateCacheLookup {
        $requestedDate = $this->calendarDate($requestedRateDate);
        $today = $this->calendarDate($currentFamilyDate);

        if ($requestedDate == $today) {
            return $this->currentDateCache->findByLookup(
                $sourceCurrency,
                $targetCurrency,
                $requestedDate,
                $requestedProvider,
            ) ?? ExchangeRateCacheLookup::notCached();
        }

        if ($requestedDate > $today) {
            return ExchangeRateCacheLookup::notCached();
        }

        $rate = $this->exchangeRates->findByLookup(
            $sourceCurrency,
            $targetCurrency,
            $requestedDate,
            $requestedProvider,
        );
        if ($rate !== null && $this->isHistoricalRateFresh($rate, $today, $now)) {
            return ExchangeRateCacheLookup::rateFound($rate);
        }

        $miss = $this->lookupMisses->findByLookup(
            $sourceCurrency,
            $targetCurrency,
            $requestedDate,
            $requestedProvider,
        );
        if ($miss !== null && $miss->getExpiresAt() > $now) {
            return ExchangeRateCacheLookup::confirmedMiss();
        }

        return ExchangeRateCacheLookup::notCached();
    }

    public function cacheRate(
        ExchangeRate $rate,
        DateTimeImmutable $currentFamilyDate,
        ?DateTimeImmutable $versionAt = null,
    ): ExchangeRate {
        $requestedDate = $this->calendarDate($rate->getRequestedRateDate());
        $today = $this->calendarDate($currentFamilyDate);
        if ($requestedDate == $today) {
            $this->currentDateCache->save(
                $rate->getSourceCurrency(),
                $rate->getTargetCurrency(),
                $requestedDate,
                $rate->getRequestedProvider(),
                ExchangeRateCacheLookup::rateFound($rate),
                $versionAt ?? $rate->getRetrievedAt(),
                $rate->getRetrievedAt(),
                $this->currentDateTtlSeconds,
            );

            return $rate;
        }

        if ($requestedDate > $today) {
            return $rate;
        }

        return $this->exchangeRates->save($rate);
    }

    public function cacheConfirmedMiss(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        DateTimeImmutable $checkedAt,
        DateTimeImmutable $currentFamilyDate,
        ?DateTimeImmutable $versionAt = null,
    ): ?ExchangeRateLookupMiss {
        $requestedDate = $this->calendarDate($requestedRateDate);
        $today = $this->calendarDate($currentFamilyDate);
        if ($requestedDate == $today) {
            $this->currentDateCache->save(
                $sourceCurrency,
                $targetCurrency,
                $requestedDate,
                $requestedProvider,
                ExchangeRateCacheLookup::confirmedMiss(),
                $versionAt ?? $checkedAt,
                $checkedAt,
                $this->currentDateTtlSeconds,
            );

            return null;
        }

        if ($requestedDate > $today) {
            return null;
        }

        $expiresAt = $requestedDate < $this->oneCalendarMonthBefore($today)
            ? $this->addCalendarMonth($checkedAt)
            : $checkedAt->add(new DateInterval('PT' . $this->recentMissTtlSeconds . 'S'));
        $miss = ExchangeRateLookupMiss::create(
            requestedProvider: $requestedProvider,
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            requestedRateDate: $requestedDate,
            checkedAt: $checkedAt,
            expiresAt: $expiresAt,
        );

        return $this->lookupMisses->save($miss);
    }

    private function isHistoricalRateFresh(
        ExchangeRate $rate,
        DateTimeImmutable $today,
        DateTimeImmutable $now,
    ): bool {
        $requestedDate = $this->calendarDate($rate->getRequestedRateDate());
        if ($requestedDate < $this->oneCalendarMonthBefore($today)) {
            return true;
        }

        $ageInDays = (int) $requestedDate->diff($today)->format('%a');
        $ttlSeconds = $ageInDays <= 7 ? $this->recentRateTtlSeconds : $this->monthlyRateTtlSeconds;
        $expiresAt = $rate->getRetrievedAt()->add(new DateInterval('PT' . $ttlSeconds . 'S'));

        return $expiresAt > $now;
    }

    private function calendarDate(DateTimeImmutable $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date->format('Y-m-d'), new DateTimeZone('UTC'));
    }

    private function oneCalendarMonthBefore(DateTimeImmutable $date): DateTimeImmutable
    {
        $previousMonth = $date->modify('first day of this month')->modify('-1 month');
        $day = min((int) $date->format('j'), (int) $previousMonth->format('t'));

        return $previousMonth->setDate(
            (int) $previousMonth->format('Y'),
            (int) $previousMonth->format('n'),
            $day,
        );
    }

    private function addCalendarMonth(DateTimeImmutable $date): DateTimeImmutable
    {
        $nextMonth = $date->modify('first day of next month');
        $day = min((int) $date->format('j'), (int) $nextMonth->format('t'));

        return $nextMonth->setDate(
            (int) $nextMonth->format('Y'),
            (int) $nextMonth->format('n'),
            $day,
        );
    }
}

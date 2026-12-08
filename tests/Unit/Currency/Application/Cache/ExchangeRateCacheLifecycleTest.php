<?php

namespace App\Tests\Unit\Currency\Application\Cache;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Cache\CurrentDateRateCacheInterface;
use App\Currency\Application\Cache\ExchangeRateCacheLifecycle;
use App\Currency\Application\Cache\ExchangeRateCacheLookup;
use App\Currency\Application\Cache\ExchangeRateCacheLookupStatus;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\Entity\ExchangeRateLookupMiss;
use App\Currency\Domain\Repository\ExchangeRateLookupMissRepositoryInterface;
use App\Currency\Domain\Repository\ExchangeRateRepositoryInterface;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExchangeRateCacheLifecycleTest extends TestCase
{
    public function testCurrentDateRatesAreCachedInRedisForOneHourOnly(): void
    {
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::never())->method('findByLookup');
        $rates->expects(self::never())->method('save');
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::never())->method('findByLookup');
        $misses->expects(self::never())->method('save');
        $currentCache = new InMemoryCurrentDateRateCache();
        $lifecycle = $this->createLifecycle($rates, $misses, $currentCache);
        $rate = $this->createRate('2026-12-08', '2026-12-08T10:00:00+00:00');

        $savedRate = $lifecycle->cacheRate($rate, new DateTimeImmutable('2026-12-08'));
        $lookup = $lifecycle->lookup(
            $rate->getSourceCurrency(),
            $rate->getTargetCurrency(),
            $rate->getRequestedRateDate(),
            $rate->getRequestedProvider(),
            new DateTimeImmutable('2026-12-08'),
            new DateTimeImmutable('2026-12-08T10:30:00+00:00'),
        );

        self::assertSame($rate, $savedRate);
        self::assertSame(3600, $currentCache->lastTtlSeconds);
        self::assertSame(ExchangeRateCacheLookupStatus::RATE_FOUND, $lookup->status);
        self::assertSame($rate, $lookup->rate);
    }

    public function testCurrentDateConfirmedMissesAreCachedInRedisInsteadOfPostgres(): void
    {
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::never())->method('save');
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::never())->method('save');
        $currentCache = new InMemoryCurrentDateRateCache();
        $lifecycle = $this->createLifecycle($rates, $misses, $currentCache);
        $date = new DateTimeImmutable('2026-12-08');
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');

        $savedMiss = $lifecycle->cacheConfirmedMiss(
            $source,
            $target,
            $date,
            'nbp',
            new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
            $date,
        );
        $lookup = $lifecycle->lookup(
            $source,
            $target,
            $date,
            'nbp',
            $date,
            new DateTimeImmutable('2026-12-08T10:30:00+00:00'),
        );

        self::assertNull($savedMiss);
        self::assertSame(3600, $currentCache->lastTtlSeconds);
        self::assertSame(ExchangeRateCacheLookupStatus::CONFIRMED_MISS, $lookup->status);
    }

    public function testRecentHistoricalRateExpiresAfterOneDay(): void
    {
        $rate = $this->createRate('2026-12-01', '2026-12-07T12:00:00+00:00');
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::once())->method('findByLookup')->willReturn($rate);
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::never())->method('findByLookup');
        $lifecycle = $this->createLifecycle($rates, $misses, new InMemoryCurrentDateRateCache());

        $lookup = $lifecycle->lookup(
            $rate->getSourceCurrency(),
            $rate->getTargetCurrency(),
            $rate->getRequestedRateDate(),
            $rate->getRequestedProvider(),
            new DateTimeImmutable('2026-12-08'),
            new DateTimeImmutable('2026-12-08T11:59:59+00:00'),
        );

        self::assertSame(ExchangeRateCacheLookupStatus::RATE_FOUND, $lookup->status);
        self::assertSame($rate, $lookup->rate);
    }

    public function testExpiredHistoricalRateDoesNotSuppressLookup(): void
    {
        $rate = $this->createRate('2026-12-01', '2026-12-07T12:00:00+00:00');
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::once())->method('findByLookup')->willReturn($rate);
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::once())->method('findByLookup')->willReturn(null);
        $lifecycle = $this->createLifecycle($rates, $misses, new InMemoryCurrentDateRateCache());

        $lookup = $lifecycle->lookup(
            $rate->getSourceCurrency(),
            $rate->getTargetCurrency(),
            $rate->getRequestedRateDate(),
            $rate->getRequestedProvider(),
            new DateTimeImmutable('2026-12-08'),
            new DateTimeImmutable('2026-12-08T12:00:00+00:00'),
        );

        self::assertSame(ExchangeRateCacheLookupStatus::NOT_CACHED, $lookup->status);
    }

    public function testHistoricalRateFromEightDaysAgoUsesOneWeekTtl(): void
    {
        $rate = $this->createRate('2026-11-30', '2026-12-01T12:00:00+00:00');
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::once())->method('findByLookup')->willReturn($rate);
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::never())->method('findByLookup');
        $lifecycle = $this->createLifecycle($rates, $misses, new InMemoryCurrentDateRateCache());

        $lookup = $lifecycle->lookup(
            $rate->getSourceCurrency(),
            $rate->getTargetCurrency(),
            $rate->getRequestedRateDate(),
            $rate->getRequestedProvider(),
            new DateTimeImmutable('2026-12-08'),
            new DateTimeImmutable('2026-12-08T11:59:59+00:00'),
        );

        self::assertSame(ExchangeRateCacheLookupStatus::RATE_FOUND, $lookup->status);
    }

    public function testRateExactlyOneCalendarMonthOldStillUsesOneWeekTtl(): void
    {
        $rate = $this->createRate('2026-02-28', '2026-03-01T12:00:00+00:00');
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::once())->method('findByLookup')->willReturn($rate);
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::once())->method('findByLookup')->willReturn(null);
        $lifecycle = $this->createLifecycle($rates, $misses, new InMemoryCurrentDateRateCache());

        $lookup = $lifecycle->lookup(
            $rate->getSourceCurrency(),
            $rate->getTargetCurrency(),
            $rate->getRequestedRateDate(),
            $rate->getRequestedProvider(),
            new DateTimeImmutable('2026-03-31'),
            new DateTimeImmutable('2026-03-31T12:00:00+00:00'),
        );

        self::assertSame(ExchangeRateCacheLookupStatus::NOT_CACHED, $lookup->status);
    }

    public function testHistoricalRateOlderThanOneCalendarMonthNeverExpires(): void
    {
        $rate = $this->createRate('2026-02-27', '2026-03-01T12:00:00+00:00');
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::once())->method('findByLookup')->willReturn($rate);
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::never())->method('findByLookup');
        $lifecycle = $this->createLifecycle($rates, $misses, new InMemoryCurrentDateRateCache());

        $lookup = $lifecycle->lookup(
            $rate->getSourceCurrency(),
            $rate->getTargetCurrency(),
            $rate->getRequestedRateDate(),
            $rate->getRequestedProvider(),
            new DateTimeImmutable('2026-03-31'),
            new DateTimeImmutable('2027-03-31T12:00:00+00:00'),
        );

        self::assertSame(ExchangeRateCacheLookupStatus::RATE_FOUND, $lookup->status);
    }

    public function testHistoricalConfirmedMissUsesDateAgeBasedExpiry(): void
    {
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $requestedDate = new DateTimeImmutable('2026-12-01');
        $checkedAt = new DateTimeImmutable('2026-12-08T10:00:00+00:00');
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::once())
            ->method('save')
            ->with(self::callback(static function (ExchangeRateLookupMiss $miss): bool {
                self::assertSame('2026-12-09T10:00:00+00:00', $miss->getExpiresAt()->format('Y-m-d\TH:i:sP'));

                return true;
            }))
            ->willReturnCallback(static fn(ExchangeRateLookupMiss $miss): ExchangeRateLookupMiss => $miss);
        $lifecycle = $this->createLifecycle(
            $this->createMock(ExchangeRateRepositoryInterface::class),
            $misses,
            new InMemoryCurrentDateRateCache(),
        );

        $savedMiss = $lifecycle->cacheConfirmedMiss(
            $source,
            $target,
            $requestedDate,
            'nbp',
            $checkedAt,
            new DateTimeImmutable('2026-12-08'),
        );

        self::assertNotNull($savedMiss);
    }

    public function testHistoricalMissOlderThanOneCalendarMonthExpiresAfterOneMonth(): void
    {
        $checkedAt = new DateTimeImmutable('2026-12-08T10:00:00+00:00');
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::once())
            ->method('save')
            ->with(self::callback(static function (ExchangeRateLookupMiss $miss): bool {
                self::assertSame('2027-01-08T10:00:00+00:00', $miss->getExpiresAt()->format('Y-m-d\TH:i:sP'));

                return true;
            }))
            ->willReturnCallback(static fn(ExchangeRateLookupMiss $miss): ExchangeRateLookupMiss => $miss);
        $lifecycle = $this->createLifecycle(
            $this->createMock(ExchangeRateRepositoryInterface::class),
            $misses,
            new InMemoryCurrentDateRateCache(),
        );

        $savedMiss = $lifecycle->cacheConfirmedMiss(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-11-07'),
            'nbp',
            $checkedAt,
            new DateTimeImmutable('2026-12-08'),
        );

        self::assertNotNull($savedMiss);
    }

    public function testHistoricalMissAtExpiryIsNotAHit(): void
    {
        $miss = ExchangeRateLookupMiss::create(
            requestedProvider: 'nbp',
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            requestedRateDate: new DateTimeImmutable('2026-12-01'),
            checkedAt: new DateTimeImmutable('2026-12-07T10:00:00+00:00'),
            expiresAt: new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
        );
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::once())->method('findByLookup')->willReturn(null);
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::once())->method('findByLookup')->willReturn($miss);
        $lifecycle = $this->createLifecycle($rates, $misses, new InMemoryCurrentDateRateCache());

        $lookup = $lifecycle->lookup(
            $miss->getSourceCurrency(),
            $miss->getTargetCurrency(),
            $miss->getRequestedRateDate(),
            $miss->getRequestedProvider(),
            new DateTimeImmutable('2026-12-08'),
            new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
        );

        self::assertSame(ExchangeRateCacheLookupStatus::NOT_CACHED, $lookup->status);
    }

    public function testPreviousDayRateIsSavedUnderItsOwnHistoricalLookup(): void
    {
        $rate = $this->createRate('2026-12-07', '2026-12-08T10:00:00+00:00');
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::once())->method('save')->with($rate)->willReturn($rate);
        $currentCache = new InMemoryCurrentDateRateCache();
        $lifecycle = $this->createLifecycle(
            $rates,
            $this->createMock(ExchangeRateLookupMissRepositoryInterface::class),
            $currentCache,
        );

        $lifecycle->cacheRate($rate, new DateTimeImmutable('2026-12-08'));
        $previousDayLookup = $lifecycle->lookup(
            $rate->getSourceCurrency(),
            $rate->getTargetCurrency(),
            new DateTimeImmutable('2026-12-07'),
            $rate->getRequestedProvider(),
            new DateTimeImmutable('2026-12-08'),
            new DateTimeImmutable('2026-12-08T10:30:00+00:00'),
        );

        self::assertSame(ExchangeRateCacheLookupStatus::NOT_CACHED, $previousDayLookup->status);
        self::assertSame([], $currentCache->entries);
    }

    public function testFutureDateIsNotCached(): void
    {
        $rates = $this->createMock(ExchangeRateRepositoryInterface::class);
        $rates->expects(self::never())->method('findByLookup');
        $rates->expects(self::never())->method('save');
        $misses = $this->createMock(ExchangeRateLookupMissRepositoryInterface::class);
        $misses->expects(self::never())->method('findByLookup');
        $currentCache = new InMemoryCurrentDateRateCache();
        $lifecycle = $this->createLifecycle($rates, $misses, $currentCache);

        $lookup = $lifecycle->lookup(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-09'),
            'nbp',
            new DateTimeImmutable('2026-12-08'),
            new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
        );

        self::assertSame(ExchangeRateCacheLookupStatus::NOT_CACHED, $lookup->status);
        self::assertSame([], $currentCache->entries);
    }

    private function createLifecycle(
        ExchangeRateRepositoryInterface $rates,
        ExchangeRateLookupMissRepositoryInterface $misses,
        CurrentDateRateCacheInterface $currentCache,
    ): ExchangeRateCacheLifecycle {
        return new ExchangeRateCacheLifecycle(
            $rates,
            $misses,
            $currentCache,
            currentDateTtlSeconds: 3600,
            recentRateTtlSeconds: 86400,
            monthlyRateTtlSeconds: 604800,
            recentMissTtlSeconds: 86400,
        );
    }

    private function createRate(string $requestedDate, string $retrievedAt): ExchangeRate
    {
        return ExchangeRate::create(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            rate: ExchangeRateValue::fromString('1.2345'),
            requestedRateDate: new DateTimeImmutable($requestedDate),
            rateDate: new DateTimeImmutable($requestedDate),
            publishedAt: null,
            requestedProvider: 'nbp',
            provider: 'NBP',
            retrievedAt: new DateTimeImmutable($retrievedAt),
        );
    }
}

final class InMemoryCurrentDateRateCache implements CurrentDateRateCacheInterface
{
    /** @var array<string, ExchangeRateCacheLookup> */
    public array $entries = [];

    public ?int $lastTtlSeconds = null;

    #[\Override]
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateCacheLookup {
        return $this->entries[$this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider)] ?? null;
    }

    #[\Override]
    public function save(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        ExchangeRateCacheLookup $lookup,
        DateTimeImmutable $versionAt,
        DateTimeImmutable $observedAt,
        int $ttlSeconds,
    ): void {
        $this->entries[$this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider)] = $lookup;
        $this->lastTtlSeconds = $ttlSeconds;
    }

    private function key(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): string {
        return serialize([
            $requestedProvider,
            (string) $sourceCurrency,
            (string) $targetCurrency,
            $requestedRateDate->format('Y-m-d'),
        ]);
    }
}

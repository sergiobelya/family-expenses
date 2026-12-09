<?php

namespace App\Tests\Unit\Currency\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Cache\ExchangeRateCacheLookup;
use App\Currency\Application\Cache\ExchangeRateCacheLookupStatus;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Infrastructure\Persistence\Redis\RedisCurrentDateRateCache;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;
use Predis\Client;

final class RedisCurrentDateRateCacheTest extends TestCase
{
    public function testKeepsProviderAndRequestedDateScopesIndependent(): void
    {
        $cache = new RedisCurrentDateRateCache(
            new InMemoryPredisClient(new DateTimeImmutable('2026-12-08T10:00:05+00:00')),
        );
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $today = new DateTimeImmutable('2026-12-08');
        $cache->save(
            $source,
            $target,
            $today,
            'nbp',
            ExchangeRateCacheLookup::rateFound($this->createRate($today, 'nbp')),
            new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
            3600,
        );

        $providerHit = $cache->findByLookup($source, $target, $today, 'nbp');
        $blendedScope = $cache->findByLookup($source, $target, $today, null);
        $otherProvider = $cache->findByLookup($source, $target, $today, 'ecb');
        $previousDay = $cache->findByLookup($source, $target, new DateTimeImmutable('2026-12-07'), 'nbp');

        self::assertSame(ExchangeRateCacheLookupStatus::RATE_FOUND, $providerHit?->status);
        self::assertNull($blendedScope);
        self::assertNull($otherProvider);
        self::assertNull($previousDay);
    }

    public function testStoresAndReadsConfirmedMisses(): void
    {
        $cache = new RedisCurrentDateRateCache(
            new InMemoryPredisClient(new DateTimeImmutable('2026-12-08T10:00:05+00:00')),
        );
        $lookup = ExchangeRateCacheLookup::confirmedMiss();
        $cache->save(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-08'),
            null,
            $lookup,
            new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
            3600,
        );

        $cached = $cache->findByLookup(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-08'),
            null,
        );

        self::assertSame(ExchangeRateCacheLookupStatus::CONFIRMED_MISS, $cached?->status);
    }

    public function testOlderRateDoesNotReplaceNewerCachedRate(): void
    {
        $cache = new RedisCurrentDateRateCache(
            new InMemoryPredisClient(new DateTimeImmutable('2026-12-08T10:00:05+00:00')),
        );
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $date = new DateTimeImmutable('2026-12-08');
        $newerRate = $this->createRate($date, 'nbp', new DateTimeImmutable('2026-12-08T10:00:10+00:00'));
        $olderRate = $this->createRate($date, 'nbp', new DateTimeImmutable('2026-12-08T10:00:00+00:00'));

        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($newerRate),
            $newerRate->getRetrievedAt(),
            3600,
        );
        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($olderRate),
            $olderRate->getRetrievedAt(),
            3600,
        );

        $cached = $cache->findByLookup($source, $target, $date, 'nbp');

        self::assertSame(
            $newerRate->getRetrievedAt()->format('Uu'),
            $cached?->rate?->getRetrievedAt()->format('Uu'),
        );
    }

    public function testExpiredRateIsNotGivenANewTtlWhenCachedLate(): void
    {
        $cache = new RedisCurrentDateRateCache(new InMemoryPredisClient());
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $date = new DateTimeImmutable('2026-12-08');
        $rate = $this->createRate($date, 'nbp', new DateTimeImmutable('-10 seconds'));

        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($rate),
            $rate->getRetrievedAt(),
            1,
        );

        self::assertNull($cache->findByLookup($source, $target, $date, 'nbp'));
    }

    public function testExpiredEntryIsNotReturned(): void
    {
        $cache = new RedisCurrentDateRateCache(new InMemoryPredisClient());
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $date = new DateTimeImmutable('2026-12-08');
        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::confirmedMiss(),
            new DateTimeImmutable(),
            1,
        );
        usleep(1_100_000);

        self::assertNull($cache->findByLookup($source, $target, $date, 'nbp'));
    }

    private function createRate(
        DateTimeImmutable $requestedDate,
        string $requestedProvider,
        ?DateTimeImmutable $retrievedAt = null,
    ): ExchangeRate {
        return ExchangeRate::create(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            rate: ExchangeRateValue::fromString('1.2345'),
            requestedRateDate: $requestedDate,
            rateDate: $requestedDate,
            publishedAt: null,
            requestedProvider: $requestedProvider,
            provider: strtoupper($requestedProvider),
            retrievedAt: $retrievedAt ?? new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
        );
    }
}

final class InMemoryPredisClient extends Client
{
    /** @var array<string, array{observed_at: string, lookup: string, expires_at: int}> */
    private array $hashes = [];

    public function __construct(private ?DateTimeImmutable $now = null) {}

    /** @param array<array-key, mixed> $arguments */
    #[\Override]
    public function __call($method, $arguments)
    {
        if ($method === 'hget') {
            $key = (string) $arguments[0];
            $field = (string) $arguments[1];
            $this->expireIfNeeded($key);

            return $this->hashes[$key][$field] ?? null;
        }

        if ($method === 'del') {
            unset($this->hashes[(string) $arguments[0]]);

            return 1;
        }

        if ($method === 'eval') {
            [$script, $numberOfKeys, $key, $observedAt, $lookup, $expiresAt] = $arguments;
            TestCase::assertSame(1, $numberOfKeys);
            TestCase::assertStringContainsString('tonumber(existingObservedAt) > tonumber(ARGV[1])', $script);
            $key = (string) $key;
            $observedAt = (string) $observedAt;
            $lookup = (string) $lookup;
            $expiresAt = (string) $expiresAt;
            $this->expireIfNeeded($key);
            if (isset($this->hashes[$key]) && (int) $this->hashes[$key]['observed_at'] > (int) $observedAt) {
                return 0;
            }

            if ((int) $expiresAt <= $this->nowInMilliseconds()) {
                unset($this->hashes[$key]);

                return 0;
            }

            $this->hashes[$key] = [
                'observed_at' => $observedAt,
                'lookup' => $lookup,
                'expires_at' => (int) $expiresAt,
            ];

            return 1;
        }

        throw new LogicException(sprintf('Unexpected Redis command: %s', $method));
    }

    private function expireIfNeeded(string $key): void
    {
        if (isset($this->hashes[$key]) && $this->hashes[$key]['expires_at'] <= $this->nowInMilliseconds()) {
            unset($this->hashes[$key]);
        }
    }

    private function nowInMilliseconds(): int
    {
        $now = $this->now ?? new DateTimeImmutable();

        return $now->getTimestamp() * 1000 + (int) substr($now->format('u'), 0, 3);
    }
}

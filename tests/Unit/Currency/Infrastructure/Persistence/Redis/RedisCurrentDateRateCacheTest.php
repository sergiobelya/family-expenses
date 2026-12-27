<?php

namespace App\Tests\Unit\Currency\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Cache\ExchangeRateCacheLookup;
use App\Currency\Application\Cache\ExchangeRateCacheLookupStatus;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateMethod;
use App\Currency\Infrastructure\Persistence\Redis\CurrentDateRateCachePayloadCodec;
use App\Currency\Infrastructure\Persistence\Redis\RedisCurrentDateRateCache;
use App\Tests\Fixtures\SerializedObjectPayloadMarker;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;
use Predis\Client;

final class RedisCurrentDateRateCacheTest extends TestCase
{
    public function testKeepsProviderAndRequestedDateScopesIndependent(): void
    {
        $cache = $this->createCache(new DateTimeImmutable('2026-12-08T10:00:05+00:00'));
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $today = new DateTimeImmutable('2026-12-08');
        $observedAt = new DateTimeImmutable('+10 seconds');
        $cache->save(
            $source,
            $target,
            $today,
            'nbp',
            ExchangeRateCacheLookup::rateFound($this->createRate($today, 'nbp')),
            $observedAt,
            $observedAt,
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
        $cache = $this->createCache(new DateTimeImmutable('2026-12-08T10:00:05+00:00'));
        $lookup = ExchangeRateCacheLookup::confirmedMiss();
        $observedAt = new DateTimeImmutable('+10 seconds');
        $cache->save(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-08'),
            null,
            $lookup,
            $observedAt,
            $observedAt,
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

    public function testRoundTripsCompletedCurrentDateResolutionsAndFallbackProvenance(): void
    {
        $cache = $this->createCache();
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $today = new DateTimeImmutable('2026-12-08');
        $observedAt = new DateTimeImmutable('+10 seconds');
        $publishedAt = new DateTimeImmutable('2026-12-05T07:11:12.123456+01:00');
        $retrievedAt = new DateTimeImmutable('2026-12-08T10:00:00.654321+00:00');
        $rate = ExchangeRate::create(
            sourceCurrency: $source,
            targetCurrency: $target,
            rate: ExchangeRateValue::fromString('0.123456789012345678901234567890'),
            requestedRateDate: new DateTimeImmutable('2026-12-07'),
            rateDate: new DateTimeImmutable('2026-12-05'),
            publishedAt: $publishedAt,
            requestedProvider: null,
            provider: 'frankfurter',
            retrievedAt: $retrievedAt,
            method: ExchangeRateMethod::CROSS_RATE,
        );
        $cache->save(
            $source,
            $target,
            $today,
            'nbp',
            ExchangeRateCacheLookup::completedRateFound($rate, true, true),
            $observedAt,
            $observedAt,
            3600,
        );
        $cache->save(
            $source,
            $target,
            $today,
            null,
            ExchangeRateCacheLookup::completedMiss(),
            $observedAt,
            $observedAt,
            3600,
        );

        $cachedRate = $cache->findByLookup($source, $target, $today, 'nbp');
        $cachedMiss = $cache->findByLookup($source, $target, $today, null);

        self::assertNotNull($cachedRate);
        self::assertNotNull($cachedMiss);
        self::assertNotNull($cachedRate->rate);
        self::assertSame(ExchangeRateCacheLookupStatus::RATE_FOUND, $cachedRate->status);
        self::assertTrue($cachedRate->completeResolution);
        self::assertTrue($cachedRate->providerFallbackUsed);
        self::assertTrue($cachedRate->previousDayFallbackUsed);
        self::assertSame($rate->getRate()->value, $cachedRate->rate->getRate()->value);
        self::assertSame((string) $rate->getId(), (string) $cachedRate->rate->getId());
        self::assertSame((string) $rate->getSourceCurrency(), (string) $cachedRate->rate->getSourceCurrency());
        self::assertSame((string) $rate->getTargetCurrency(), (string) $cachedRate->rate->getTargetCurrency());
        self::assertNull($cachedRate->rate->getRequestedProvider());
        self::assertSame($rate->getProvider(), $cachedRate->rate->getProvider());
        self::assertSame($rate->getMethod(), $cachedRate->rate->getMethod());
        self::assertSame($publishedAt->format('Uu'), $cachedRate->rate->getPublishedAt()?->format('Uu'));
        self::assertSame($retrievedAt->format('Uu'), $cachedRate->rate->getRetrievedAt()->format('Uu'));
        self::assertSame(
            $rate->getRateDate()->format('Y-m-d'),
            $cachedRate->rate->getRateDate()->format('Y-m-d'),
        );
        self::assertSame(
            $rate->getRequestedRateDate()->format('Y-m-d'),
            $cachedRate->rate->getRequestedRateDate()->format('Y-m-d'),
        );
        self::assertSame(ExchangeRateCacheLookupStatus::CONFIRMED_MISS, $cachedMiss->status);
        self::assertTrue($cachedMiss->completeResolution);
    }

    public function testMalformedAndUnsupportedPayloadsAreDeletedAsCacheMisses(): void
    {
        $date = new DateTimeImmutable('2026-12-08');
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $validPayload = (new CurrentDateRateCachePayloadCodec())->encode(
            ExchangeRateCacheLookup::rateFound($this->createRate($date, 'nbp')),
            $source,
            $target,
            $date,
            'nbp',
        );
        $payloads = [
            '{invalid json',
            str_replace('"version":2', '"version":3', $validPayload),
            str_replace('"rate":"1.2345"', '"rate":1.2345', $validPayload),
        ];

        foreach ($payloads as $payload) {
            $redis = new InMemoryPredisClient();
            $cache = new RedisCurrentDateRateCache($redis, new CurrentDateRateCachePayloadCodec());
            $cache->save(
                $source,
                $target,
                $date,
                'nbp',
                ExchangeRateCacheLookup::rateFound($this->createRate($date, 'nbp')),
                new DateTimeImmutable(),
                new DateTimeImmutable(),
                3600,
            );
            $redis->replaceLookupPayload($payload);

            self::assertNull($cache->findByLookup($source, $target, $date, 'nbp'));
            self::assertNull($redis->lookupPayload());
        }
    }

    public function testLegacySerializedObjectsAreNotInstantiated(): void
    {
        $redis = new InMemoryPredisClient();
        $cache = new RedisCurrentDateRateCache($redis, new CurrentDateRateCachePayloadCodec());
        $date = new DateTimeImmutable('2026-12-08');
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($this->createRate($date, 'nbp')),
            new DateTimeImmutable(),
            new DateTimeImmutable(),
            3600,
        );
        $redis->replaceLookupPayload(base64_encode(serialize(new SerializedObjectPayloadMarker())));

        self::assertNull($cache->findByLookup($source, $target, $date, 'nbp'));
        self::assertNull($redis->lookupPayload());
    }

    public function testCacheKeyUsesVersionedJsonNamespace(): void
    {
        $redis = new InMemoryPredisClient();
        $cache = new RedisCurrentDateRateCache($redis, new CurrentDateRateCachePayloadCodec());
        $date = new DateTimeImmutable('2026-12-08');

        $cache->save(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            $date,
            'nbp',
            ExchangeRateCacheLookup::confirmedMiss(),
            new DateTimeImmutable(),
            new DateTimeImmutable(),
            3600,
        );

        $key = $redis->lastKey();
        self::assertNotNull($key);
        self::assertStringStartsWith('family-expenses:currency:current-rate:v2:', $key);
    }

    public function testOlderRateDoesNotReplaceNewerCachedRate(): void
    {
        $cache = $this->createCache(new DateTimeImmutable('2026-12-08T10:00:05+00:00'));
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $date = new DateTimeImmutable('2026-12-08');
        $newerRateObservedAt = new DateTimeImmutable('-10 seconds');
        $olderRateObservedAt = new DateTimeImmutable();
        $newerRate = $this->createRate($date, 'nbp', $newerRateObservedAt);
        $olderRate = $this->createRate($date, 'nbp', $olderRateObservedAt);

        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($newerRate),
            $newerRateObservedAt,
            $newerRate->getRetrievedAt(),
            3600,
        );
        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($olderRate),
            $newerRateObservedAt->modify('-10 seconds'),
            $olderRate->getRetrievedAt(),
            3600,
        );

        $cached = $cache->findByLookup($source, $target, $date, 'nbp');

        self::assertSame(
            $newerRate->getRetrievedAt()->format('Uu'),
            $cached?->rate?->getRetrievedAt()->format('Uu'),
        );
    }

    public function testExpiryStartsAtObservationTimeRatherThanVersionTime(): void
    {
        $cache = $this->createCache();
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $date = new DateTimeImmutable('2026-12-08');
        $versionAt = new DateTimeImmutable('-2 hours');
        $observedAt = new DateTimeImmutable();

        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($this->createRate($date, 'nbp', $observedAt)),
            $versionAt,
            $observedAt,
            3600,
        );

        self::assertNotNull($cache->findByLookup($source, $target, $date, 'nbp'));
    }

    public function testFirstResultWinsWhenVersionTimestampsAreEqual(): void
    {
        $cache = $this->createCache();
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('USD');
        $date = new DateTimeImmutable('2026-12-08');
        $observedAt = new DateTimeImmutable();
        $firstRate = $this->createRate($date, 'nbp', $observedAt);
        $secondRate = ExchangeRate::create(
            sourceCurrency: $source,
            targetCurrency: $target,
            rate: ExchangeRateValue::fromString('9.99'),
            requestedRateDate: $date,
            rateDate: $date,
            publishedAt: null,
            requestedProvider: 'nbp',
            provider: 'NBP',
            retrievedAt: $observedAt,
        );
        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($firstRate),
            $observedAt,
            $observedAt,
            3600,
        );
        $cache->save(
            $source,
            $target,
            $date,
            'nbp',
            ExchangeRateCacheLookup::rateFound($secondRate),
            $observedAt,
            $observedAt,
            3600,
        );

        $cached = $cache->findByLookup($source, $target, $date, 'nbp');

        self::assertSame($firstRate->getRate()->value, $cached?->rate?->getRate()->value);
    }

    public function testExpiredRateIsNotGivenANewTtlWhenCachedLate(): void
    {
        $cache = $this->createCache();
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
            $rate->getRetrievedAt(),
            1,
        );

        self::assertNull($cache->findByLookup($source, $target, $date, 'nbp'));
    }

    public function testExpiredEntryIsNotReturned(): void
    {
        $cache = $this->createCache();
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

    private function createCache(?DateTimeImmutable $now = null): RedisCurrentDateRateCache
    {
        return new RedisCurrentDateRateCache(
            new InMemoryPredisClient($now),
            new CurrentDateRateCachePayloadCodec(),
        );
    }
}

final class InMemoryPredisClient extends Client
{
    /** @var array<string, array{version_at: string, observed_at: string, lookup: string, expires_at: int, complete_resolution: string}> */
    private array $hashes = [];
    private ?string $lastKey = null;

    public function __construct(private ?DateTimeImmutable $now = null) {}

    /** @param array<array-key, mixed> $arguments */
    #[\Override]
    public function __call($method, $arguments)
    {
        if ($method === 'hget') {
            $key = (string) $arguments[0];
            $this->lastKey = $key;
            $field = (string) $arguments[1];
            $this->expireIfNeeded($key);

            return $this->hashes[$key][$field] ?? null;
        }

        if ($method === 'del') {
            unset($this->hashes[(string) $arguments[0]]);

            return 1;
        }

        if ($method === 'eval') {
            [$script, $numberOfKeys, $key, $versionAt, $lookup, $expiresAt, $completeResolution, $observedAt] = $arguments;
            TestCase::assertSame(1, $numberOfKeys);
            TestCase::assertStringContainsString('existingCompleteResolution >= incomingCompleteResolution', $script);
            $key = (string) $key;
            $this->lastKey = $key;
            $versionAt = (string) $versionAt;
            $observedAt = (string) $observedAt;
            $lookup = (string) $lookup;
            $expiresAt = (string) $expiresAt;
            $completeResolution = (string) $completeResolution;
            $this->expireIfNeeded($key);
            if (isset($this->hashes[$key])) {
                $existingVersionAt = (int) $this->hashes[$key]['version_at'];
                $incomingVersionAt = (int) $versionAt;
                $existingCompleteResolution = (int) $this->hashes[$key]['complete_resolution'];
                if (
                    $existingVersionAt > $incomingVersionAt
                    || (
                        $existingVersionAt === $incomingVersionAt
                        && $existingCompleteResolution >= (int) $completeResolution
                    )
                ) {
                    return 0;
                }
            }

            if ((int) $expiresAt <= $this->nowInMilliseconds()) {
                unset($this->hashes[$key]);

                return 0;
            }

            $this->hashes[$key] = [
                'version_at' => $versionAt,
                'observed_at' => $observedAt,
                'lookup' => $lookup,
                'expires_at' => (int) $expiresAt,
                'complete_resolution' => $completeResolution,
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

    public function replaceLookupPayload(string $payload): void
    {
        if (count($this->hashes) !== 1) {
            throw new LogicException('Expected exactly one cached lookup.');
        }

        $key = array_key_first($this->hashes);
        $this->hashes[$key]['lookup'] = $payload;
    }

    public function lookupPayload(): ?string
    {
        $key = array_key_first($this->hashes);

        return $key === null ? null : $this->hashes[$key]['lookup'];
    }

    public function lastKey(): ?string
    {
        return $this->lastKey;
    }
}

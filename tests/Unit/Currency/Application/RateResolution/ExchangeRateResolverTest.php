<?php

namespace App\Tests\Unit\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\Cache\ExchangeRateCacheLifecycle;
use App\Currency\Application\Cache\ExchangeRateCacheLookupStatus;
use App\Currency\Application\Exception\ExchangeRateProviderException;
use App\Currency\Application\Exception\ExchangeRateProviderFailureReason;
use App\Currency\Application\Provider\ExchangeRateProviderInterface;
use App\Currency\Application\Provider\ExchangeRateQuote;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Application\RateResolution\ExchangeRateResolutionStatus;
use App\Currency\Application\RateResolution\ExchangeRateResolver;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExchangeRateResolverTest extends TestCase
{
    public function testReturnsFreshPreferredProviderCacheHitWithoutCallingProvider(): void
    {
        $date = new DateTimeImmutable('2026-12-07');
        $rate = $this->createRate($date, 'nbp', 'NBP', '2026-12-08T09:00:00+00:00');
        $rates = new InMemoryExchangeRateRepository();
        $rates->save($rate);
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::never())->method('fetchRate');
        $resolver = $this->createResolver($rates, new InMemoryExchangeRateLookupMissRepository(), new InMemoryCurrentDateRateCache(), $provider);

        $result = $resolver->resolve(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            $date,
            'nbp',
            Timezone::fromString('Europe/Warsaw'),
            false,
        );

        self::assertSame(ExchangeRateResolutionStatus::RATE_FOUND, $result->status);
        self::assertSame($rate, $result->rate);
        self::assertFalse($result->providerFallbackUsed);
        self::assertFalse($result->previousDayFallbackUsed);
    }

    public function testUsesBlendedSourceOnlyAfterPreferredProviderConfirmsMiss(): void
    {
        $date = new DateTimeImmutable('2026-12-07');
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::exactly(2))
            ->method('fetchRate')
            ->willReturnCallback(static function (
                CurrencyCode $source,
                CurrencyCode $target,
                ?DateTimeImmutable $requestedDate,
                ?string $requestedProvider,
            ) use ($date): ?ExchangeRateQuote {
                self::assertSame($date->format('Y-m-d'), $requestedDate?->format('Y-m-d'));
                if ($requestedProvider === 'nbp') {
                    return null;
                }

                self::assertNull($requestedProvider);

                return new ExchangeRateQuote(
                    $source,
                    $target,
                    ExchangeRateValue::fromString('4.25'),
                    $date,
                    'frankfurter',
                );
            });
        $resolver = $this->createResolver(
            new InMemoryExchangeRateRepository(),
            new InMemoryExchangeRateLookupMissRepository(),
            new InMemoryCurrentDateRateCache(),
            $provider,
        );

        $result = $resolver->resolve(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            $date,
            'nbp',
            Timezone::fromString('Europe/Warsaw'),
            true,
        );

        self::assertSame(ExchangeRateResolutionStatus::RATE_FOUND, $result->status);
        self::assertNotNull($result->rate);
        self::assertSame('frankfurter', $result->rate->getProvider());
        self::assertNull($result->rate->getRequestedProvider());
        self::assertTrue($result->providerFallbackUsed);
        self::assertFalse($result->previousDayFallbackUsed);
    }

    public function testChecksPreviousDayAfterBothSourcesConfirmExactDateMiss(): void
    {
        $date = new DateTimeImmutable('2026-12-07');
        $previousDate = new DateTimeImmutable('2026-12-06');
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::exactly(4))
            ->method('fetchRate')
            ->willReturnCallback(static function (
                CurrencyCode $source,
                CurrencyCode $target,
                ?DateTimeImmutable $requestedDate,
                ?string $requestedProvider,
            ) use ($date, $previousDate): ?ExchangeRateQuote {
                static $call = 0;
                $expectedDate = $call < 2 ? $date : $previousDate;
                $expectedProvider = $call % 2 === 0 ? 'nbp' : null;
                self::assertSame($expectedDate->format('Y-m-d'), $requestedDate?->format('Y-m-d'));
                self::assertSame($expectedProvider, $requestedProvider);
                $call++;

                if ($call < 4) {
                    return null;
                }

                return new ExchangeRateQuote(
                    $source,
                    $target,
                    ExchangeRateValue::fromString('4.20'),
                    $previousDate,
                    'frankfurter',
                );
            });
        $resolver = $this->createResolver(
            new InMemoryExchangeRateRepository(),
            new InMemoryExchangeRateLookupMissRepository(),
            new InMemoryCurrentDateRateCache(),
            $provider,
        );

        $result = $resolver->resolve(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            $date,
            'nbp',
            Timezone::fromString('Europe/Warsaw'),
            true,
        );

        self::assertSame(ExchangeRateResolutionStatus::RATE_FOUND, $result->status);
        self::assertSame('2026-12-06', $result->rate?->getRequestedRateDate()->format('Y-m-d'));
        self::assertTrue($result->providerFallbackUsed);
        self::assertTrue($result->previousDayFallbackUsed);
    }

    public function testCurrentDateLookupUsesLatestEndpointAndRedisCache(): void
    {
        $today = new DateTimeImmutable('2026-12-08');
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::once())
            ->method('fetchRate')
            ->with(
                self::isInstanceOf(CurrencyCode::class),
                self::isInstanceOf(CurrencyCode::class),
                null,
                'nbp',
            )
            ->willReturn(new ExchangeRateQuote(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                ExchangeRateValue::fromString('4.30'),
                new DateTimeImmutable('2026-12-07'),
                'NBP',
            ));
        $rates = new InMemoryExchangeRateRepository();
        $currentCache = new InMemoryCurrentDateRateCache();
        $resolver = $this->createResolver(
            $rates,
            new InMemoryExchangeRateLookupMissRepository(),
            $currentCache,
            $provider,
        );

        $result = $resolver->resolve(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            $today,
            'nbp',
            Timezone::fromString('Europe/Warsaw'),
            true,
        );

        self::assertSame(ExchangeRateResolutionStatus::RATE_FOUND, $result->status);
        self::assertNotNull($result->rate);
        self::assertSame('2026-12-08', $result->rate->getRequestedRateDate()->format('Y-m-d'));
        self::assertSame('2026-12-07', $result->rate->getRateDate()->format('Y-m-d'));
        self::assertFalse($result->previousDayFallbackUsed);
        self::assertSame([], $rates->entries);
        $cached = $currentCache->findByLookup(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            $today,
            'nbp',
        );
        self::assertNotNull($cached);
        self::assertSame(ExchangeRateCacheLookupStatus::RATE_FOUND, $cached->status);
        self::assertSame($result->rate, $cached->rate);
    }

    public function testTechnicalProviderFailureIsNotCachedAsConfirmedMiss(): void
    {
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::once())
            ->method('fetchRate')
            ->willThrowException(new ExchangeRateProviderException(ExchangeRateProviderFailureReason::TRANSPORT_ERROR));
        $misses = new InMemoryExchangeRateLookupMissRepository();
        $resolver = $this->createResolver(
            new InMemoryExchangeRateRepository(),
            $misses,
            new InMemoryCurrentDateRateCache(),
            $provider,
        );

        try {
            $resolver->resolve(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                new DateTimeImmutable('2026-12-07'),
                'nbp',
                Timezone::fromString('Europe/Warsaw'),
                true,
            );
            self::fail('Expected the technical provider exception to be propagated.');
        } catch (ExchangeRateProviderException $exception) {
            self::assertSame(ExchangeRateProviderFailureReason::TRANSPORT_ERROR, $exception->reason);
        }

        self::assertSame([], $misses->entries);
    }


    public function testRateOutcomeRoundTripsProviderAndDateFallbackProvenance(): void
    {
        $requestedDate = new DateTimeImmutable('2026-12-08');
        $rate = $this->createRate(
            new DateTimeImmutable('2026-12-07'),
            null,
            'frankfurter',
            '2026-12-08T10:00:00+00:00',
        );
        $resolution = ExchangeRateResolution::rateFound(
            $requestedDate,
            $rate,
            true,
            true,
        );

        $restored = ExchangeRateResolution::fromOutcomePayload(
            $resolution->toOutcomePayload(),
        );

        self::assertSame(ExchangeRateResolutionStatus::RATE_FOUND, $restored->status);
        self::assertSame($rate->getRate()->value, $restored->rate?->getRate()->value);
        self::assertTrue($restored->providerFallbackUsed);
        self::assertTrue($restored->previousDayFallbackUsed);
    }

    private function createResolver(
        InMemoryExchangeRateRepository $rates,
        InMemoryExchangeRateLookupMissRepository $misses,
        InMemoryCurrentDateRateCache $currentCache,
        ExchangeRateProviderInterface $provider,
    ): ExchangeRateResolver {
        return new ExchangeRateResolver(
            new ExchangeRateCacheLifecycle($rates, $misses, $currentCache, 3600, 86400, 604800, 86400),
            $provider,
            new FixedClock(new DateTimeImmutable('2026-12-08T10:00:00+00:00')),
        );
    }

    private function createRate(
        DateTimeImmutable $requestedDate,
        ?string $requestedProvider,
        string $provider,
        string $retrievedAt,
    ): ExchangeRate {
        return ExchangeRate::create(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('4.20'),
            $requestedDate,
            $requestedDate,
            null,
            $requestedProvider,
            $provider,
            new DateTimeImmutable($retrievedAt),
        );
    }

}

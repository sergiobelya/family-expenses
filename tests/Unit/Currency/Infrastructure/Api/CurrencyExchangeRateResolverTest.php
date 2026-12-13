<?php

namespace App\Tests\Unit\Currency\Infrastructure\Api;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\Api\ExchangeRateResolutionView;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Application\RateResolution\ExchangeRateResolverInterface as InternalExchangeRateResolverInterface;
use App\Currency\Application\Api\ExchangeRateReadModel;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Infrastructure\Api\CurrencyExchangeRateResolver;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CurrencyExchangeRateResolverTest extends TestCase
{
    public function testMapsResolvedRateToPublicApiView(): void
    {
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('PLN');
        $date = new DateTimeImmutable('2026-12-10');
        $timezone = Timezone::fromString('UTC');
        $exchangeRate = ExchangeRate::create(
            $source,
            $target,
            ExchangeRateValue::fromString('4.1234'),
            $date,
            $date,
            null,
            'ECB',
            'ECB',
            new DateTimeImmutable('2026-12-10T12:00:00+00:00'),
        );
        $resolver = $this->createMock(InternalExchangeRateResolverInterface::class);
        $resolver->expects(self::once())
            ->method('resolve')
            ->with($source, $target, $date, 'ECB', $timezone, true)
            ->willReturn(ExchangeRateResolution::rateFound($date, $exchangeRate, true, false));

        $result = (new CurrencyExchangeRateResolver($resolver))->resolve($source, $target, $date, 'ECB', $timezone);

        self::assertEquals(
            new ExchangeRateResolutionView(ExchangeRateReadModel::fromExchangeRate($exchangeRate), true),
            $result,
        );
    }

    public function testReturnsNullWhenNoRateIsAvailable(): void
    {
        $date = new DateTimeImmutable('2026-12-10');
        $resolver = $this->createMock(InternalExchangeRateResolverInterface::class);
        $resolver->expects(self::once())
            ->method('resolve')
            ->willReturn(ExchangeRateResolution::unavailable($date));

        self::assertNull((new CurrencyExchangeRateResolver($resolver))->resolve(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            $date,
            'ECB',
            Timezone::fromString('UTC'),
        ));
    }
}

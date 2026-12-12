<?php

namespace App\Tests\Unit\Currency\Application\ReadModel;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateId;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Application\ReadModel\ExchangeRateReadModel;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateMethod;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExchangeRateReadModelTest extends TestCase
{
    public function testProjectsExchangeRateIntoPublishedReadContract(): void
    {
        $id = ExchangeRateId::generate();
        $requestedRateDate = new DateTimeImmutable('2026-12-05');
        $rateDate = new DateTimeImmutable('2026-12-04');
        $exchangeRate = ExchangeRate::create(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            rate: ExchangeRateValue::fromString('1.123456789'),
            requestedRateDate: $requestedRateDate,
            rateDate: $rateDate,
            publishedAt: null,
            requestedProvider: 'nbp',
            provider: 'frankfurter',
            retrievedAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
            method: ExchangeRateMethod::CROSS_RATE,
            id: $id,
        );

        $resolution = ExchangeRateResolution::rateFound(
            $requestedRateDate,
            $exchangeRate,
            providerFallbackUsed: false,
            previousDayFallbackUsed: false,
        );
        $readModel = ExchangeRateReadModel::fromResolution($resolution);
        self::assertNotNull($readModel);

        self::assertSame($id, $readModel->id);
        self::assertSame('EUR', (string) $readModel->sourceCurrency);
        self::assertSame('USD', (string) $readModel->targetCurrency);
        self::assertSame('1.123456789', (string) $readModel->value);
        self::assertEquals($requestedRateDate, $readModel->requestedRateDate);
        self::assertEquals($rateDate, $readModel->rateDate);
        self::assertSame('cross_rate', $readModel->method);
        self::assertSame('frankfurter', $readModel->provider);
    }
}

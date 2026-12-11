<?php

namespace App\Tests\Unit\Expense\Application;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateId;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseConversionSnapshot::class)]
final class ExpenseConversionSnapshotTest extends TestCase
{
    public function testSerializesAndRestoresRateAndExchangeRateIdWithoutLoss(): void
    {
        $exchangeRateId = ExchangeRateId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1');
        $rate = ExchangeRate::create(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            rate: ExchangeRateValue::fromString('1.123456789012345678901234567890123456789'),
            requestedRateDate: new DateTimeImmutable('2026-12-05'),
            rateDate: new DateTimeImmutable('2026-12-04'),
            publishedAt: null,
            requestedProvider: 'nbp',
            provider: 'NBP',
            retrievedAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
            id: $exchangeRateId,
        );
        $snapshot = ExpenseConversionSnapshot::automatic(
            rate: $rate,
            requestedRateDate: new DateTimeImmutable('2026-12-05'),
            requestedProvider: 'nbp',
            providerFallbackUsed: false,
            persistedRate: true,
        );

        $restored = ExpenseConversionSnapshot::fromArray($snapshot->toArray());

        self::assertSame(ExpenseConversionRateType::AUTOMATIC, $restored->rateType);
        self::assertSame('1.123456789012345678901234567890123456789', (string) $restored->rateUsed);
        self::assertEquals($exchangeRateId, $restored->exchangeRateId);
        self::assertSame('2026-12-05', $restored->requestedRateDate->format('Y-m-d'));
        self::assertSame('2026-12-04', $restored->rateDate->format('Y-m-d'));
    }
}

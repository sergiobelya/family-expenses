<?php

namespace App\Tests\Unit\Currency\Domain\Entity;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Exception\InvalidExchangeRateException;
use App\Currency\Domain\Entity\ExchangeRateLookupMiss;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExchangeRateLookupMissTest extends TestCase
{
    public function testKeepsTheRequestedProviderScopeAndExpiry(): void
    {
        $checkedAt = new DateTimeImmutable('2026-12-06T12:00:00+00:00');
        $expiresAt = new DateTimeImmutable('2026-12-07T12:00:00+00:00');
        $miss = ExchangeRateLookupMiss::create(
            requestedProvider: null,
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            requestedRateDate: new DateTimeImmutable('2026-12-05T18:30:00+00:00'),
            checkedAt: $checkedAt,
            expiresAt: $expiresAt,
        );

        self::assertNull($miss->getRequestedProvider());
        self::assertSame('2026-12-05', $miss->getRequestedRateDate()->format('Y-m-d'));
        self::assertSame($checkedAt, $miss->getCheckedAt());
        self::assertSame($expiresAt, $miss->getExpiresAt());
    }

    public function testRejectsNonPositiveExpiryWindow(): void
    {
        $checkedAt = new DateTimeImmutable('2026-12-06T12:00:00+00:00');

        $this->expectException(InvalidExchangeRateException::class);
        ExchangeRateLookupMiss::create(
            requestedProvider: 'nbp',
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            requestedRateDate: new DateTimeImmutable('2026-12-05'),
            checkedAt: $checkedAt,
            expiresAt: $checkedAt,
        );
    }
}

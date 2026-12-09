<?php

namespace App\Tests\Unit\Expense\Application\Conversion;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\ExpenseConversionSnapshot;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseConversionCalculator::class)]
final class ExpenseConversionCalculatorTest extends TestCase
{
    public function testConvertsAndRoundsHalfUpToTargetMinorUnit(): void
    {
        $snapshot = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('0.5'),
            new DateTimeImmutable('2026-01-15', new \DateTimeZone('UTC')),
        );

        $converted = (new ExpenseConversionCalculator())->convert('0.01', CurrencyCode::fromString('PLN'), $snapshot);

        self::assertSame('0.01', $converted->toDecimalString());
    }

    public function testPreservesAValidConversionRoundedToZero(): void
    {
        $snapshot = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('0.001'),
            new DateTimeImmutable('2026-01-15', new \DateTimeZone('UTC')),
        );

        $converted = (new ExpenseConversionCalculator())->convert('0.01', CurrencyCode::fromString('PLN'), $snapshot);

        self::assertSame('0', $converted->toDecimalString());
    }
}

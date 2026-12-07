<?php

namespace App\Tests\Unit\Currency\Domain\ValueObject;

use App\Currency\Domain\Exception\InvalidExchangeRateException;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use PHPUnit\Framework\TestCase;

final class ExchangeRateValueTest extends TestCase
{
    public function testPreservesAnExactPositiveDecimalString(): void
    {
        $value = '0.123456789012345678901234567890123456789';

        self::assertSame($value, (string) ExchangeRateValue::fromString($value));
    }

    public function testRejectsZeroNegativeAndNonDecimalValues(): void
    {
        $values = ['0', '0.0000', '-1.25', '+1.25', '1e-5', '01.25', '1,25'];
        $rejectedValues = 0;
        foreach ($values as $value) {
            try {
                ExchangeRateValue::fromString($value);
                self::fail(sprintf('Expected "%s" to be rejected.', $value));
            } catch (InvalidExchangeRateException) {
                ++$rejectedValues;
            }
        }

        self::assertSame(count($values), $rejectedValues);
    }
}

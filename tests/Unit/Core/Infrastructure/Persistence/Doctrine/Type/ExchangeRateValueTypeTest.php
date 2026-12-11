<?php

namespace App\Tests\Unit\Core\Infrastructure\Persistence\Doctrine\Type;

use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Infrastructure\Persistence\Doctrine\Type\ExchangeRateValueType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use PHPUnit\Framework\TestCase;

final class ExchangeRateValueTypeTest extends TestCase
{
    public function testConvertsAnExchangeRateValueToAndFromDatabaseValueWithoutPrecisionLoss(): void
    {
        $type = new ExchangeRateValueType();
        $platform = $this->createMock(AbstractPlatform::class);
        $value = ExchangeRateValue::fromString('1.123456789012345678901234567890123456789');

        self::assertSame((string) $value, $type->convertToDatabaseValue($value, $platform));
        self::assertEquals($value, $type->convertToPHPValue((string) $value, $platform));
    }

    public function testPreservesNullValues(): void
    {
        $type = new ExchangeRateValueType();
        $platform = $this->createMock(AbstractPlatform::class);

        self::assertNull($type->convertToDatabaseValue(null, $platform));
        self::assertNull($type->convertToPHPValue(null, $platform));
    }
}

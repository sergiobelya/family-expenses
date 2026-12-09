<?php

namespace App\Tests\Unit\Currency\Infrastructure\Persistence\Doctrine\Type;

use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Currency\Infrastructure\Persistence\Doctrine\Type\ExchangeRateProviderType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use PHPUnit\Framework\TestCase;

final class ExchangeRateProviderTypeTest extends TestCase
{
    public function testConvertsProviderToAndFromDatabaseValue(): void
    {
        $type = new ExchangeRateProviderType();
        $platform = $this->createMock(AbstractPlatform::class);

        self::assertSame('NBP', $type->convertToDatabaseValue(ExchangeRateProvider::fromString('nbp'), $platform));
        self::assertEquals(ExchangeRateProvider::fromString('ECB'), $type->convertToPHPValue('ecb', $platform));
    }

    public function testPreservesNullValues(): void
    {
        $type = new ExchangeRateProviderType();
        $platform = $this->createMock(AbstractPlatform::class);

        self::assertNull($type->convertToDatabaseValue(null, $platform));
        self::assertNull($type->convertToPHPValue(null, $platform));
    }
}

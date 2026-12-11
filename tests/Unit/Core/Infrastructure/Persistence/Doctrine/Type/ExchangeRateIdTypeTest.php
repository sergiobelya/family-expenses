<?php

namespace App\Tests\Unit\Core\Infrastructure\Persistence\Doctrine\Type;

use App\Core\Domain\ValueObject\ExchangeRateId;
use App\Core\Infrastructure\Persistence\Doctrine\Type\ExchangeRateIdType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use PHPUnit\Framework\TestCase;

final class ExchangeRateIdTypeTest extends TestCase
{
    public function testConvertsAnExchangeRateIdToAndFromDatabaseValue(): void
    {
        $type = new ExchangeRateIdType();
        $platform = $this->createMock(AbstractPlatform::class);
        $id = ExchangeRateId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1');

        self::assertSame((string) $id, $type->convertToDatabaseValue($id, $platform));
        self::assertEquals($id, $type->convertToPHPValue((string) $id, $platform));
    }
}

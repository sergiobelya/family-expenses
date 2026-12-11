<?php

namespace App\Tests\Unit\Core\Domain\ValueObject;

use App\Core\Domain\ValueObject\ExchangeRateId;
use PHPUnit\Framework\TestCase;

final class ExchangeRateIdTest extends TestCase
{
    public function testParsesAndPreservesAnExchangeRateId(): void
    {
        $id = '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1';

        self::assertSame($id, (string) ExchangeRateId::fromString($id));
    }
}

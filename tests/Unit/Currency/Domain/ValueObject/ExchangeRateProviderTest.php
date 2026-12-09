<?php

namespace App\Tests\Unit\Currency\Domain\ValueObject;

use App\Currency\Domain\Exception\ExchangeRateProviderValidationError;
use App\Currency\Domain\Exception\InvalidExchangeRateProviderException;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExchangeRateProvider::class)]
final class ExchangeRateProviderTest extends TestCase
{
    public function testListsEveryStaticallySupportedProviderWithStableIdsAndNames(): void
    {
        $providers = ExchangeRateProvider::all();
        $ids = array_map(static fn(ExchangeRateProvider $provider): string => $provider->id, $providers);

        self::assertCount(111, $providers);
        self::assertCount(count($ids), array_unique($ids));
        self::assertContains('NBP', $ids);
        self::assertContains('NBU', $ids);
        self::assertContains('ECB', $ids);
        self::assertContains('AMCM', $ids);
        self::assertContains('INFOREURO', $ids);
        foreach ($providers as $provider) {
            self::assertNotSame('', $provider->name);
            self::assertSame($provider->id, strtoupper($provider->id));
        }
    }

    public function testNormalizesSupportedProviderIds(): void
    {
        $provider = ExchangeRateProvider::fromString(' nbp ');

        self::assertSame('NBP', $provider->id);
        self::assertSame('Narodowy Bank Polski', $provider->name);
        self::assertNull(ExchangeRateProvider::tryFromString('unsupported'));
    }

    public function testRejectsUnsupportedProviderIds(): void
    {
        try {
            ExchangeRateProvider::fromString('unsupported');
            self::fail('Expected an unsupported provider exception.');
        } catch (InvalidExchangeRateProviderException $exception) {
            self::assertSame(ExchangeRateProviderValidationError::UNSUPPORTED_PROVIDER, $exception->reason);
        }
    }
}

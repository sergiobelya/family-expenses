<?php

namespace App\Tests\Unit\Presentation\Telegram\Keyboard;

use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Presentation\Telegram\Keyboard\ExchangeRateProviderOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExchangeRateProviderOptions::class)]
final class ExchangeRateProviderOptionsTest extends TestCase
{
    public function testPagesExposeEverySupportedProviderExactlyOnce(): void
    {
        $ids = [];
        for ($page = 0; $page < ExchangeRateProviderOptions::pageCount(); ++$page) {
            foreach (ExchangeRateProviderOptions::page($page) as $provider) {
                $ids[] = $provider->id;
            }
        }

        self::assertCount(count(ExchangeRateProvider::all()), $ids);
        self::assertCount(count($ids), array_unique($ids));
        self::assertSame(12, ExchangeRateProviderOptions::pageCount());
        self::assertCount(1, ExchangeRateProviderOptions::page(11));
    }

    public function testPageNumbersAreClampedToAvailablePages(): void
    {
        $providerIds = static fn(int $page): array => array_map(
            static fn(ExchangeRateProvider $provider): string => $provider->id,
            ExchangeRateProviderOptions::page($page),
        );

        self::assertSame($providerIds(0), $providerIds(-1));
        self::assertSame($providerIds(11), $providerIds(100));
    }
}

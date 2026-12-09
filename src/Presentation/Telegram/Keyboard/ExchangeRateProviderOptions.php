<?php

namespace App\Presentation\Telegram\Keyboard;

use App\Currency\Domain\ValueObject\ExchangeRateProvider;

final readonly class ExchangeRateProviderOptions
{
    private const int PAGE_SIZE = 10;

    /** @return list<ExchangeRateProvider> */
    public static function page(int $page): array
    {
        $providers = ExchangeRateProvider::all();
        $normalizedPage = self::normalizePage($page);

        return array_slice($providers, $normalizedPage * self::PAGE_SIZE, self::PAGE_SIZE);
    }

    public static function pageCount(): int
    {
        return (int) ceil(count(ExchangeRateProvider::all()) / self::PAGE_SIZE);
    }

    public static function normalizePage(int $page): int
    {
        return min(max(0, $page), self::pageCount() - 1);
    }
}

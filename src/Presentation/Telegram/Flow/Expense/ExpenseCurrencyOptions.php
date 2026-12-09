<?php

namespace App\Presentation\Telegram\Flow\Expense;

final class ExpenseCurrencyOptions
{
    public const array QUICK_CURRENCIES = ['PLN', 'UAH', 'EUR', 'USD'];

    /**
     * @param list<string> $recentCurrencies
     * @return list<string>
     */
    public static function forDraft(string $currentCurrency, array $recentCurrencies): array
    {
        $currencies = array_values(array_unique([...$recentCurrencies, ...self::QUICK_CURRENCIES]));
        if (!in_array($currentCurrency, $currencies, true)) {
            $currencies[] = $currentCurrency;
        }

        return $currencies;
    }
}

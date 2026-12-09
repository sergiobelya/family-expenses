<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Currency\Domain\ValueObject\ExchangeRateValue;
use InvalidArgumentException;

final readonly class ManualExpenseRateParser
{
    private const int MAX_DECIMAL_PLACES = 6;

    public function parse(string $value): ExchangeRateValue
    {
        $value = trim($value);
        if (preg_match('/\A(?:0|[1-9][0-9]*)(?:[.,][0-9]{1,' . self::MAX_DECIMAL_PLACES . '})?\z/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid manual exchange rate.');
        }

        try {
            return ExchangeRateValue::fromString(str_replace(',', '.', $value));
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Invalid manual exchange rate.', previous: $exception);
        }
    }
}

<?php

namespace App\Expense\Application\Conversion;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Application\ExpenseConversionSnapshot;

final readonly class ExpenseConversionCalculator
{
    public function convert(string $amount, CurrencyCode $sourceCurrency, ExpenseConversionSnapshot $snapshot): MoneyAmount
    {
        $sourceAmount = MoneyAmount::fromDecimalWithValidation($amount, $sourceCurrency);

        return $sourceAmount->multiplyByRate($snapshot->rateUsed, $snapshot->targetCurrency);
    }
}

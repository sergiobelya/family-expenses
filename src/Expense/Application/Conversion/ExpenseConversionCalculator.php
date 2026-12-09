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
        $targetCurrency = $snapshot->targetCurrency;
        $precision = MoneyAmount::getMaxPrecision((string) $targetCurrency);
        /** @var numeric-string $sourceDecimal */
        $sourceDecimal = $sourceAmount->toDecimalString();
        /** @var numeric-string $rate */
        $rate = (string) $snapshot->rateUsed;
        $scaledAmount = bcmul(
            $sourceDecimal,
            $rate,
            $precision + 1,
        );
        [$whole, $fraction] = array_pad(explode('.', $scaledAmount, 2), 2, '');
        $fraction = str_pad($fraction, $precision + 1, '0');
        $minorUnits = ltrim($whole . substr($fraction, 0, $precision), '0');
        $minorUnits = $minorUnits === '' ? '0' : $minorUnits;
        /** @var numeric-string&non-empty-string $minorUnitsToRound */
        $minorUnitsToRound = $minorUnits;
        if ((int) $fraction[$precision] >= 5) {
            $minorUnits = bcadd($minorUnitsToRound, '1', 0);
        }

        return MoneyAmount::fromMinorUnitsAllowZero($minorUnits, $targetCurrency);
    }
}

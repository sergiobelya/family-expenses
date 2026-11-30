<?php

namespace App\Expense\Domain\Allocation;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationTotals;

final readonly class ExpenseAllocationTotalsCalculator
{
    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    public function calculate(
        ?string $totalAmount,
        string $currency,
        array $allocations,
        ?int $excludedRow = null,
    ): ExpenseAllocationTotals {
        $precision = MoneyAmount::getMaxPrecision($currency);
        if ($totalAmount !== null && is_numeric($totalAmount)) {
            try {
                return $this->calculateWithMoneyAmounts(
                    $totalAmount,
                    CurrencyCode::fromString($currency),
                    $allocations,
                    $precision,
                    $excludedRow,
                );
            } catch (InvalidValueException $exception) {
                if (!in_array($exception->errorType, [
                    ErrorType::MONEY_AMOUNT_NOT_POSITIVE,
                    ErrorType::MONEY_AMOUNT_TOO_PRECISE,
                    ErrorType::MONEY_AMOUNT_TOO_PRECISE_ZERO,
                ], true)) {
                    throw $exception;
                }
            }
        }

        return $this->calculateWithDecimalMath($totalAmount, $allocations, $precision, $excludedRow);
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    private function calculateWithMoneyAmounts(
        string $totalAmount,
        CurrencyCode $currency,
        array $allocations,
        int $precision,
        ?int $excludedRow,
    ): ExpenseAllocationTotals {
        $total = MoneyAmount::fromDecimalWithValidation($totalAmount, $currency);
        $allocated = $this->sumMoneyAmounts($allocations, $currency, $excludedRow);
        if ($allocated === null) {
            /** @var numeric-string $totalValue */
            $totalValue = $total->toDecimalString();
            return new ExpenseAllocationTotals($totalValue, '0', $totalValue, $precision, '0');
        }

        return $this->moneyTotals($total, $allocated, $precision);
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    private function sumMoneyAmounts(
        array $allocations,
        CurrencyCode $currency,
        ?int $excludedRow,
    ): ?MoneyAmount {
        $total = null;
        foreach ($allocations as $index => $allocation) {
            if ($index !== $excludedRow) {
                $amount = MoneyAmount::fromDecimalWithValidation($allocation->amount, $currency);
                $total = $total === null ? $amount : $total->add($amount);
            }
        }

        return $total;
    }

    private function moneyTotals(MoneyAmount $total, MoneyAmount $allocated, int $precision): ExpenseAllocationTotals
    {
        /** @var numeric-string $totalAmount */
        $totalAmount = $total->toDecimalString();
        /** @var numeric-string $allocatedAmount */
        $allocatedAmount = $allocated->toDecimalString();
        if ($allocated->greaterThan($total)) {
            /** @var numeric-string $excess */
            $excess = $allocated->subtract($total)->toDecimalString();
            return new ExpenseAllocationTotals(
                $totalAmount,
                $allocatedAmount,
                '0',
                $precision,
                $excess,
            );
        }
        if ($allocated->equals($total)) {
            return new ExpenseAllocationTotals($totalAmount, $allocatedAmount, '0', $precision, '0');
        }

        /** @var numeric-string $remaining */
        $remaining = $total->subtract($allocated)->toDecimalString();
        return new ExpenseAllocationTotals(
            $totalAmount,
            $allocatedAmount,
            $remaining,
            $precision,
            '0',
        );
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    private function calculateWithDecimalMath(
        ?string $totalAmount,
        array $allocations,
        int $precision,
        ?int $excludedRow,
    ): ExpenseAllocationTotals {
        $allocated = $this->sumDecimalAllocations($allocations, $precision, $excludedRow);
        $total = is_numeric($totalAmount) ? $totalAmount : '0';
        $total = bcadd('0', $total, $precision);
        $comparison = bccomp($allocated, $total, $precision);
        $remaining = $comparison >= 0 ? '0' : bcsub($total, $allocated, $precision);
        $excess = $comparison > 0 ? bcsub($allocated, $total, $precision) : '0';

        return new ExpenseAllocationTotals($total, $allocated, $remaining, $precision, $excess);
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     * @return numeric-string
     */
    private function sumDecimalAllocations(array $allocations, int $precision, ?int $excludedRow): string
    {
        $total = '0';
        foreach ($allocations as $index => $allocation) {
            if ($index === $excludedRow) {
                continue;
            }
            if (!is_numeric($allocation->amount)) {
                throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT);
            }
            $total = bcadd($total, $allocation->amount, $precision);
        }

        return $total;
    }
}

<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;

final readonly class SearchExpensesQueryValidator
{
    public function validate(SearchExpensesQuery $query): void
    {
        $this->validateDateRange($query);
        $this->validateAmountRange($query);
    }

    private function validateDateRange(SearchExpensesQuery $query): void
    {
        if ($query->purchaseDateFrom !== null
            && $query->purchaseDateTo !== null
            && $query->purchaseDateFrom > $query->purchaseDateTo) {
            throw new InvalidValueException(ErrorType::EXPENSE_SEARCH_DATE_RANGE_INVALID);
        }
    }

    private function validateAmountRange(SearchExpensesQuery $query): void
    {
        $hasFrom = $query->amountFromMinorUnits !== null;
        $hasTo = $query->amountToMinorUnits !== null;
        if ($hasFrom !== $hasTo) {
            throw new InvalidValueException(ErrorType::EXPENSE_SEARCH_AMOUNT_RANGE_INCOMPLETE);
        }
        if (!$hasFrom) {
            return;
        }
        if ($query->currency === null) {
            throw new InvalidValueException(ErrorType::EXPENSE_SEARCH_AMOUNT_CURRENCY_REQUIRED);
        }
        /** @var numeric-string $amountFrom */
        $amountFrom = $query->amountFromMinorUnits;
        /** @var numeric-string $amountTo */
        $amountTo = $query->amountToMinorUnits;
        if (!ctype_digit($amountFrom) || !ctype_digit($amountTo) || bccomp($amountFrom, $amountTo) > 0) {
            throw new InvalidValueException(ErrorType::EXPENSE_SEARCH_AMOUNT_RANGE_INVALID);
        }
    }
}

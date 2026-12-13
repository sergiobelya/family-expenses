<?php

namespace App\Expense\Application\Validation;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;

final readonly class ExpenseDraftAllocationValidator
{
    public function __construct(private ExpenseAllocationValidator $allocationValidator) {}

    public function validate(ExpenseDraft $draft, CurrencyCode $currency): void
    {
        if ($draft->amount === null) {
            throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT);
        }

        $total = MoneyAmount::fromDecimalWithValidation($draft->amount, $currency);
        $this->allocationValidator->validate($total, $draft->categoryAllocations);
    }
}

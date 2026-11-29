<?php

namespace App\Expense\Domain\Allocation;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;

final readonly class ExpenseAllocationValidator
{
    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    public function validate(MoneyAmount $total, array $allocations): void
    {
        if ($allocations === []) {
            throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_EMPTY);
        }

        $seenCategories = [];
        $allocated = null;
        foreach ($allocations as $allocation) {
            $categoryId = $allocation->categoryId->toRfc4122();
            if (isset($seenCategories[$categoryId])) {
                throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_DUPLICATE_CATEGORY);
            }
            $seenCategories[$categoryId] = true;

            try {
                $amount = MoneyAmount::fromDecimalWithValidation($allocation->amount, $total->getCurrency());
            } catch (InvalidValueException $exception) {
                throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT, previous: $exception);
            }

            $allocated = $allocated === null ? $amount : $allocated->add($amount);
        }

        if ($allocated->greaterThan($total)) {
            throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_TOTAL_EXCEEDED);
        }
        if (!$allocated->equals($total)) {
            throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_TOTAL_MISMATCH);
        }
    }
}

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
        $problems = $this->collectProblems($total, $allocations);
        if ($problems !== []) {
            throw $problems[0];
        }
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     * @return list<ErrorType>
     */
    public function validateAll(MoneyAmount $total, array $allocations): array
    {
        return array_map(
            static fn(InvalidValueException $problem): ErrorType => $problem->errorType,
            $this->collectProblems($total, $allocations),
        );
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     * @return list<InvalidValueException>
     */
    private function collectProblems(MoneyAmount $total, array $allocations): array
    {
        if ($allocations === []) {
            return [new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_EMPTY)];
        }

        $seenCategories = [];
        $allocated = null;
        $problems = [];
        $hasInvalidAmount = false;
        foreach ($allocations as $allocation) {
            $categoryId = $allocation->categoryId->toRfc4122();
            if (isset($seenCategories[$categoryId])) {
                $problems[] = new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_DUPLICATE_CATEGORY);
            } else {
                $seenCategories[$categoryId] = true;
            }

            try {
                $amount = MoneyAmount::fromDecimalWithValidation($allocation->amount, $total->getCurrency());
            } catch (InvalidValueException $exception) {
                $problems[] = new InvalidValueException(
                    ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT,
                    previous: $exception,
                );
                $hasInvalidAmount = true;
                continue;
            }

            $allocated = $allocated === null ? $amount : $allocated->add($amount);
        }

        if (!$hasInvalidAmount) {
            array_push($problems, ...$this->validateTotal($total, $allocated));
        }

        return $problems;
    }

    /**
     * @return list<InvalidValueException>
     */
    private function validateTotal(MoneyAmount $total, ?MoneyAmount $allocated): array
    {
        if ($allocated === null) {
            throw new \LogicException('A non-empty valid allocation list must have a total amount.');
        }

        if ($allocated->greaterThan($total)) {
            return [new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_TOTAL_EXCEEDED)];
        }

        if (!$allocated->equals($total)) {
            return [new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_TOTAL_MISMATCH)];
        }

        return [];
    }
}

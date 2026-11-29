<?php

namespace App\Expense\Application\Validation;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ExpenseAllocationCountValidator
{
    public function __construct(
        #[Autowire('%app.expense.allocations.max_rows%')]
        private int $maxRows = 20,
    ) {
    }

    public function canAdd(int $currentRows): bool
    {
        return $currentRows < $this->maxRows;
    }

    public function isWithinLimit(int $rows): bool
    {
        return $rows <= $this->maxRows;
    }

    /**
     * @throws InvalidValueException if the number of allocations exceeds the configured maximum
     */
    public function validate(int $rows): void
    {
        if (!$this->isWithinLimit($rows)) {
            throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_LIMIT_EXCEEDED);
        }
    }
}

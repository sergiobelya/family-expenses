<?php

namespace App\Expense\Domain;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;

final readonly class ExpenseDraftAllocation
{
    public function __construct(
        public CategoryId $categoryId,
        public string $amount,
    ) {
        if (!is_numeric($amount)) {
            throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT);
        }
    }

    /** @return array{category_id: string, amount: string} */
    public function toArray(): array
    {
        return [
            'category_id' => $this->categoryId->toRfc4122(),
            'amount' => $this->amount,
        ];
    }
}

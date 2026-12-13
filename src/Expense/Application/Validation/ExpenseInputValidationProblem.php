<?php

namespace App\Expense\Application\Validation;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;

final readonly class ExpenseInputValidationProblem
{
    /**
     * @param array<string, mixed> $properties
     */
    public function __construct(
        public ErrorType $errorType,
        public array $properties = [],
    ) {}

    public static function fromException(InvalidValueException $exception): self
    {
        return new self($exception->errorType, $exception->properties);
    }
}

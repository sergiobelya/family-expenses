<?php

namespace App\Expense\Application\Validation;

use App\Expense\Application\Command\AddExpenseCommand;
use LogicException;

final readonly class ExpenseInputValidationResult
{
    /**
     * @param list<ExpenseInputValidationProblem> $problems
     */
    private function __construct(
        public ?AddExpenseCommand $command,
        public array $problems,
    ) {}

    public static function valid(AddExpenseCommand $command): self
    {
        return new self($command, []);
    }

    /**
     * @param list<ExpenseInputValidationProblem> $problems
     */
    public static function invalid(array $problems): self
    {
        if ($problems === []) {
            throw new LogicException('An invalid expense input result must contain at least one problem.');
        }

        return new self(null, $problems);
    }

    public function isValid(): bool
    {
        return $this->command !== null;
    }
}

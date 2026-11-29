<?php

namespace App\Presentation\Telegram\Flow\Expense;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class AddExpenseStepRouter
{
    /**
     * @param iterable<AddExpenseStepInterface> $steps
     */
    public function __construct(
        #[AutowireIterator('app.expense_add_step')]
        private iterable $steps
    ) {
    }

    public function resolve(ExpenseDraftSession $draftSession): ?AddExpenseStepInterface
    {
        foreach ($this->steps as $step) {
            if ($step->supports($draftSession)) {
                return $step;
            }
        }

        return null;
    }
}

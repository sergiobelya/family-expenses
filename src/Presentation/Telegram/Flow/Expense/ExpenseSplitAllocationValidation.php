<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseDraftAllocationValidator;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;

final readonly class ExpenseSplitAllocationValidation
{
    public function __construct(
        private ExpenseDraftScreen $draftScreen,
        private ExpenseSplitCalculator $calculator,
        private ExpenseDraftAllocationValidator $draftAllocationValidator,
        private ExpenseAllocationCountValidator $allocationCountValidator,
        private CoreExceptionMapper $exceptionMapper,
    ) {}

    public function canAddRow(ExpenseDraft $draft): bool
    {
        return $this->allocationCountValidator->canAdd(count($draft->categoryAllocations));
    }

    public function errorKey(TelegramFamilyMemberContext $context, ExpenseDraft $draft): ?string
    {
        if (!$this->allocationCountValidator->isWithinLimit(count($draft->categoryAllocations))) {
            return 'expense.add.split.error.limit';
        }
        $categoryNames = $this->draftScreen->categoryNames($context);
        foreach ($draft->categoryAllocations as $allocation) {
            if (!isset($categoryNames[$allocation->categoryId->toRfc4122()])) {
                return 'expense.add.split.error.category';
            }
        }

        try {
            $this->draftAllocationValidator->validate(
                $draft,
                CurrencyCode::fromString($this->calculator->currency($context, $draft)),
            );
        } catch (InvalidValueException $exception) {
            return $this->exceptionMapper->map($exception)->getMessage();
        }

        return null;
    }
}

<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;

final readonly class ExpenseSplitAllocationValidation
{
    public function __construct(
        private ExpenseDraftScreen $draftScreen,
        private ExpenseSplitCalculator $calculator,
        private ExpenseAllocationValidator $allocationValidator,
        private ExpenseAllocationCountValidator $allocationCountValidator,
        private CoreExceptionMapper $exceptionMapper,
    ) {
    }

    public function canAddRow(ExpenseDraftSession $draftSession): bool
    {
        return $this->allocationCountValidator->canAdd(count($draftSession->draft->categoryAllocations));
    }

    public function errorKey(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): ?string
    {
        if (!$this->allocationCountValidator->isWithinLimit(count($draftSession->draft->categoryAllocations))) {
            return 'expense.add.split.error.limit';
        }
        $categoryNames = $this->draftScreen->categoryNames($context);
        foreach ($draftSession->draft->categoryAllocations as $allocation) {
            if (!isset($categoryNames[$allocation->categoryId->toRfc4122()])) {
                return 'expense.add.split.error.category';
            }
        }

        try {
            $this->validateDomainAllocations($context, $draftSession);
        } catch (InvalidValueException $exception) {
            return $this->exceptionMapper->map($exception)->getMessage();
        }

        return null;
    }

    private function validateDomainAllocations(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): void
    {
        if ($draftSession->draft->amount === null) {
            throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT);
        }
        $total = MoneyAmount::fromDecimalWithValidation(
            $draftSession->draft->amount,
            CurrencyCode::fromString($this->calculator->currency($context, $draftSession))
        );
        $this->allocationValidator->validate($total, $draftSession->draft->categoryAllocations);
    }
}

<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Domain\ExpenseAllocationData;
use App\Expense\Domain\ExpenseAllocationValidator;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftAllocation;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ExpenseSplitAllocationValidation
{
    public function __construct(
        private ExpenseDraftScreen $draftScreen,
        private ExpenseSplitCalculator $calculator,
        private ExpenseAllocationValidator $allocationValidator,
        private CoreExceptionMapper $exceptionMapper,
        #[Autowire('%app.expense.allocations.max_rows%')]
        private int $maxRows = 20,
    ) {
    }

    public function canAddRow(ExpenseDraft $draft): bool
    {
        return count($draft->categoryAllocations) < $this->maxRows;
    }

    public function errorKey(TelegramFamilyMemberContext $context, ExpenseDraft $draft): ?string
    {
        if (count($draft->categoryAllocations) > $this->maxRows) {
            return 'expense.add.split.error.limit';
        }
        $categoryNames = $this->draftScreen->categoryNames($context);
        foreach ($draft->categoryAllocations as $allocation) {
            if (!isset($categoryNames[$allocation->categoryId->toRfc4122()])) {
                return 'expense.add.split.error.category';
            }
        }

        try {
            $this->validateDomainAllocations($context, $draft);
        } catch (InvalidValueException $exception) {
            return $this->exceptionMapper->map($exception)->getMessage();
        }

        return null;
    }

    private function validateDomainAllocations(TelegramFamilyMemberContext $context, ExpenseDraft $draft): void
    {
        if ($draft->amount === null) {
            throw new InvalidValueException(ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT);
        }
        $total = MoneyAmount::fromDecimalWithValidation(
            $draft->amount,
            CurrencyCode::fromString($this->calculator->currency($context, $draft))
        );
        $allocationData = array_map(
            static fn (ExpenseDraftAllocation $allocation): ExpenseAllocationData => new ExpenseAllocationData(
                $allocation->categoryId,
                $allocation->amount
            ),
            $draft->categoryAllocations
        );
        $this->allocationValidator->validate($total, $allocationData);
    }
}
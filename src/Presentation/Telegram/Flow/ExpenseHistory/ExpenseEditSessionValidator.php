<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;

final readonly class ExpenseEditSessionValidator
{
    public function __construct(
        private ExpenseAmountValidator $amountValidator,
        private ExpenseAllocationCountValidator $allocationCountValidator,
        private ExpenseAllocationValidator $allocationValidator,
    ) {}

    public function isReadyToSave(ExpenseEditSession $session): bool
    {
        try {
            if (!in_array($session->currency, CurrencyCode::supportedCodes(), true)) {
                return false;
            }
            $currency = CurrencyCode::fromString($session->currency);
            $amount = MoneyAmount::fromDecimalWithValidation($session->amount, $currency);
            $this->amountValidator->validate($amount);
            $this->allocationCountValidator->validate(count($session->allocations));

            $allocations = [];
            foreach ($session->allocations as $allocation) {
                if ($allocation->categoryId === null || $allocation->amount === null) {
                    return false;
                }
                $allocationAmount = MoneyAmount::fromDecimalWithValidation($allocation->amount, $currency);
                $this->amountValidator->validate($allocationAmount);
                $allocations[] = new ExpenseAllocationData($allocation->categoryId, $allocation->amount);
            }

            $this->allocationValidator->validate($amount, $allocations);

            return true;
        } catch (InvalidValueException) {
            return false;
        }
    }

    public function canAddAllocation(ExpenseEditSession $session): bool
    {
        return $this->allocationCountValidator->canAdd(count($session->allocations));
    }
}

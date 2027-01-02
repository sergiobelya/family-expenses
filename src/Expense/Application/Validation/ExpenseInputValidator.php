<?php

namespace App\Expense\Application\Validation;

use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;
use LogicException;

final readonly class ExpenseInputValidator
{
    public function __construct(
        private ExpenseAmountValidator $amountValidator,
        private ExpenseAllocationCountValidator $allocationCountValidator,
        private ExpenseAllocationValidator $allocationValidator,
    ) {}

    public function validate(ExpenseInput $input): ExpenseInputValidationResult
    {
        $problems = [];
        $currency = $this->validateCurrency($input->currency, $problems);
        $this->validateAllocationCount(count($input->allocations), $problems);

        $amount = $currency === null ? null : $this->validateAmount($input->amount, $currency, $problems);
        if ($amount !== null) {
            $this->validateAllocations($amount, $input, $problems);
        }

        if ($problems !== []) {
            return ExpenseInputValidationResult::invalid($problems);
        }

        if ($currency === null || $amount === null) {
            throw new LogicException('A valid expense input must have a valid currency and amount.');
        }

        return ExpenseInputValidationResult::valid($this->prepareCommand($input, $currency));
    }

    /**
     * @param list<ExpenseInputValidationProblem> $problems
     */
    private function validateCurrency(string $value, array &$problems): ?CurrencyCode
    {
        try {
            return CurrencyCode::fromString($value);
        } catch (InvalidValueException $exception) {
            $problems[] = ExpenseInputValidationProblem::fromException($exception);

            return null;
        }
    }

    /**
     * @param list<ExpenseInputValidationProblem> $problems
     */
    private function validateAmount(string $value, CurrencyCode $currency, array &$problems): ?MoneyAmount
    {
        try {
            $amount = MoneyAmount::fromDecimalWithValidation($value, $currency);
        } catch (InvalidValueException $exception) {
            $problems[] = ExpenseInputValidationProblem::fromException($exception);

            return null;
        }

        try {
            $this->amountValidator->validate($amount);
        } catch (InvalidValueException $exception) {
            $problems[] = ExpenseInputValidationProblem::fromException($exception);
        }

        return $amount;
    }

    /**
     * @param list<ExpenseInputValidationProblem> $problems
     */
    private function validateAllocationCount(int $count, array &$problems): void
    {
        try {
            $this->allocationCountValidator->validate($count);
        } catch (InvalidValueException $exception) {
            $problems[] = ExpenseInputValidationProblem::fromException($exception);
        }
    }

    /**
     * @param list<ExpenseInputValidationProblem> $problems
     */
    private function validateAllocations(
        MoneyAmount $amount,
        ExpenseInput $input,
        array &$problems,
    ): void {
        foreach ($this->allocationValidator->validateAll($amount, $input->allocations) as $errorType) {
            $problems[] = new ExpenseInputValidationProblem($errorType);
        }
    }

    private function prepareCommand(ExpenseInput $input, CurrencyCode $currency): AddExpenseCommand
    {
        /** @var list<AllocationItem> $allocations */
        $allocations = [];
        foreach ($input->allocations as $allocation) {
            $allocations[] = new AllocationItem($allocation->categoryId, $allocation->amount);
        }

        return new AddExpenseCommand(
            familyId: $input->familyId,
            userId: $input->userId,
            storeId: $input->storeId,
            amount: $input->amount,
            currency: $currency->value,
            allocations: $allocations,
            purchaseDate: $input->purchaseDate,
            expectedReportingCurrency: $input->expectedReportingCurrency,
            expectedProvider: $input->expectedProvider,
            expectedTimezone: $input->expectedTimezone,
            idempotencyKey: $input->idempotencyKey,
            conversion: $input->conversion,
            saveWithoutConversion: $input->saveWithoutConversion,
            conversionRequestedProvider: $input->conversionRequestedProvider,
            commandExecutionIdempotencyKey: $input->commandExecutionIdempotencyKey,
        );
    }
}

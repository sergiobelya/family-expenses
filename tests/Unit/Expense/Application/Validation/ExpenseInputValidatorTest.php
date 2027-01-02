<?php

namespace App\Tests\Unit\Expense\Application\Validation;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Application\Validation\ExpenseInput;
use App\Expense\Application\Validation\ExpenseInputValidator;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseInputValidator::class)]
final class ExpenseInputValidatorTest extends TestCase
{
    public function testValidInputPreparesAddExpenseCommand(): void
    {
        $categoryId = CategoryId::generate();
        $input = $this->input('10.00', 'pln', [new ExpenseAllocationData($categoryId, '10.00')]);

        $result = $this->validator()->validate($input);

        self::assertTrue($result->isValid());
        self::assertSame([], $result->problems);
        self::assertInstanceOf(AddExpenseCommand::class, $result->command);
        self::assertSame($input->familyId, $result->command->familyId);
        self::assertSame($input->userId, $result->command->userId);
        self::assertSame($input->storeId, $result->command->storeId);
        self::assertSame('10.00', $result->command->amount);
        self::assertSame('PLN', $result->command->currency);
        self::assertSame($input->purchaseDate, $result->command->purchaseDate);
        self::assertSame($input->idempotencyKey, $result->command->idempotencyKey);
        self::assertSame($input->saveWithoutConversion, $result->command->saveWithoutConversion);
        self::assertEquals([new AllocationItem($categoryId, '10.00')], $result->command->allocations);
    }

    public function testCollectsCurrencyAndAllocationCountProblems(): void
    {
        $input = $this->input('10.00', 'XXX', $this->allocations(21));

        $result = $this->validator()->validate($input);

        self::assertFalse($result->isValid());
        self::assertNull($result->command);
        self::assertSame([
            ErrorType::CURRENCY_CODE_UNSUPPORTED,
            ErrorType::EXPENSE_ALLOCATION_LIMIT_EXCEEDED,
        ], array_map(static fn($problem): ErrorType => $problem->errorType, $result->problems));
    }

    public function testCollectsAmountLimitAndAllocationReconciliationProblems(): void
    {
        $input = $this->input('100000001.00', 'PLN', [
            new ExpenseAllocationData(CategoryId::generate(), '1.00'),
        ]);

        $result = $this->validator()->validate($input);

        self::assertFalse($result->isValid());
        self::assertNull($result->command);
        self::assertSame([
            ErrorType::MONEY_AMOUNT_TOO_LARGE,
            ErrorType::EXPENSE_ALLOCATION_TOTAL_MISMATCH,
        ], array_map(static fn($problem): ErrorType => $problem->errorType, $result->problems));
        self::assertSame(100_000_000, $result->problems[0]->properties['maxAmount']);
    }

    public function testCollectsAllocationCountAndInvalidAmountProblems(): void
    {
        $input = $this->input('0', 'PLN', $this->allocations(21));

        $result = $this->validator()->validate($input);

        self::assertFalse($result->isValid());
        self::assertSame([
            ErrorType::EXPENSE_ALLOCATION_LIMIT_EXCEEDED,
            ErrorType::MONEY_AMOUNT_NOT_POSITIVE,
        ], array_map(static fn($problem): ErrorType => $problem->errorType, $result->problems));
    }

    public function testCollectsIndependentAllocationProblems(): void
    {
        $categoryId = CategoryId::generate();
        $input = $this->input('10.00', 'PLN', [
            new ExpenseAllocationData($categoryId, '0.00'),
            new ExpenseAllocationData($categoryId, '10.00'),
        ]);

        $result = $this->validator()->validate($input);

        self::assertFalse($result->isValid());
        self::assertNull($result->command);
        self::assertSame([
            ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT,
            ErrorType::EXPENSE_ALLOCATION_DUPLICATE_CATEGORY,
        ], array_map(static fn($problem): ErrorType => $problem->errorType, $result->problems));
    }

    public function testRejectsInputWithoutAllocations(): void
    {
        $result = $this->validator()->validate($this->input('10.00', 'PLN', []));

        self::assertFalse($result->isValid());
        self::assertSame([
            ErrorType::EXPENSE_ALLOCATION_EMPTY,
        ], array_map(static fn($problem): ErrorType => $problem->errorType, $result->problems));
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    private function input(string $amount, string $currency, array $allocations): ExpenseInput
    {
        return new ExpenseInput(
            familyId: FamilyId::generate(),
            userId: UserId::generate(),
            storeId: StoreId::generate(),
            amount: $amount,
            currency: $currency,
            allocations: $allocations,
            purchaseDate: new DateTimeImmutable('2026-03-10T00:00:00+00:00'),
            expectedReportingCurrency: 'PLN',
            expectedProvider: null,
            expectedTimezone: 'UTC',
            idempotencyKey: 'expense-save-key',
            conversion: null,
            saveWithoutConversion: false,
            conversionRequestedProvider: null,
        );
    }

    /**
     * @return list<ExpenseAllocationData>
     */
    private function allocations(int $count): array
    {
        $allocations = [];
        for ($index = 0; $index < $count; $index++) {
            $allocations[] = new ExpenseAllocationData(CategoryId::generate(), '1.00');
        }

        return $allocations;
    }

    private function validator(): ExpenseInputValidator
    {
        return new ExpenseInputValidator(
            new ExpenseAmountValidator(),
            new ExpenseAllocationCountValidator(),
            new ExpenseAllocationValidator(),
        );
    }
}

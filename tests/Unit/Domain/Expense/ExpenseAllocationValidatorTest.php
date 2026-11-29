<?php

namespace App\Tests\Unit\Domain\Expense;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;
use PHPUnit\Framework\TestCase;

final class ExpenseAllocationValidatorTest extends TestCase
{
    public function testAcceptsExactAllocation(): void
    {
        self::expectNotToPerformAssertions();
        $this->validator()->validate($this->amount('30.00'), [
            new ExpenseAllocationData(CategoryId::generate(), '10.00'),
            new ExpenseAllocationData(CategoryId::generate(), '20.00'),
        ]);
    }

    public function testRejectsEmptyAllocations(): void
    {
        $this->assertInvalid(ErrorType::EXPENSE_ALLOCATION_EMPTY, []);
    }

    public function testRejectsInvalidAllocationAmount(): void
    {
        $this->assertInvalid(ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT, [
            new ExpenseAllocationData(CategoryId::generate(), '0.00'),
        ]);
    }

    public function testRejectsNonNumericAllocationAmount(): void
    {
        $this->assertInvalid(ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT, [
            new ExpenseAllocationData(CategoryId::generate(), 'invalid'),
        ]);
    }

    public function testRejectsDuplicateCategory(): void
    {
        $categoryId = CategoryId::generate();
        $this->assertInvalid(ErrorType::EXPENSE_ALLOCATION_DUPLICATE_CATEGORY, [
            new ExpenseAllocationData($categoryId, '10.00'),
            new ExpenseAllocationData($categoryId, '20.00'),
        ]);
    }

    public function testRejectsAllocationExceedingTotal(): void
    {
        $this->assertInvalid(ErrorType::EXPENSE_ALLOCATION_TOTAL_EXCEEDED, [
            new ExpenseAllocationData(CategoryId::generate(), '31.00'),
        ]);
    }

    public function testRejectsAllocationNotMatchingTotal(): void
    {
        $this->assertInvalid(ErrorType::EXPENSE_ALLOCATION_TOTAL_MISMATCH, [
            new ExpenseAllocationData(CategoryId::generate(), '29.00'),
        ]);
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    private function assertInvalid(ErrorType $expected, array $allocations): void
    {
        try {
            $this->validator()->validate($this->amount('30.00'), $allocations);
            self::fail('Expected invalid expense allocations.');
        } catch (InvalidValueException $exception) {
            self::assertSame($expected, $exception->errorType);
        }
    }

    private function validator(): ExpenseAllocationValidator
    {
        return new ExpenseAllocationValidator();
    }

    private function amount(string $value): MoneyAmount
    {
        return MoneyAmount::fromDecimalWithValidation($value, CurrencyCode::fromString('PLN'));
    }
}

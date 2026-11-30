<?php

namespace App\Tests\Unit\Application\Expense\Validation;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseAllocationCountValidator::class)]
final class ExpenseAllocationCountValidatorTest extends TestCase
{
    #[Test]
    public function testAllowsTheConfiguredMaximum(): void
    {
        $validator = new ExpenseAllocationCountValidator(2);

        $validator->validate(2);

        self::assertTrue($validator->isWithinLimit(2));
        self::assertFalse($validator->canAdd(2));
    }

    #[Test]
    public function testRejectsRowsAboveTheConfiguredMaximum(): void
    {
        $validator = new ExpenseAllocationCountValidator(2);

        try {
            $validator->validate(3);
            self::fail('Expected allocations above the configured maximum to be rejected.');
        } catch (InvalidValueException $exception) {
            self::assertSame(ErrorType::EXPENSE_ALLOCATION_LIMIT_EXCEEDED, $exception->errorType);
        }
    }
}

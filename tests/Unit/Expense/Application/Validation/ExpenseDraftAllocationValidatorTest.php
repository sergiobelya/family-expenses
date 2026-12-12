<?php

namespace App\Tests\Unit\Expense\Application\Validation;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Validation\ExpenseDraftAllocationValidator;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseDraftAllocationValidator::class)]
final class ExpenseDraftAllocationValidatorTest extends TestCase
{
    public function testValidatesDraftAllocationWithoutPresentationDependencies(): void
    {
        $draft = $this->draft([new ExpenseAllocationData(CategoryId::generate(), '10.00')]);
        self::expectNotToPerformAssertions();

        (new ExpenseDraftAllocationValidator(new ExpenseAllocationValidator()))->validate(
            $draft,
            CurrencyCode::fromString('PLN'),
        );
    }

    public function testRejectsAllocationsThatDoNotEqualTheDraftTotal(): void
    {
        $draft = $this->draft([new ExpenseAllocationData(CategoryId::generate(), '9.00')]);
        $exception = null;

        try {
            (new ExpenseDraftAllocationValidator(new ExpenseAllocationValidator()))->validate(
                $draft,
                CurrencyCode::fromString('PLN'),
            );
        } catch (InvalidValueException $caught) {
            $exception = $caught;
        }

        self::assertInstanceOf(InvalidValueException::class, $exception);
        self::assertSame(ErrorType::EXPENSE_ALLOCATION_TOTAL_MISMATCH, $exception->errorType);
    }

    /** @param list<ExpenseAllocationData> $allocations */
    private function draft(array $allocations): ExpenseDraft
    {
        $now = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $draft = ExpenseDraft::createNew(UserId::generate(), FamilyId::generate(), $now);
        $draft->amount = '10.00';
        $draft->categoryAllocations = $allocations;

        return $draft;
    }
}

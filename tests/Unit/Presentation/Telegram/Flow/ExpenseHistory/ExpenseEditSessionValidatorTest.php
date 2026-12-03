<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditAllocation;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSession;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSessionValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use DateTimeImmutable;

#[CoversClass(ExpenseEditSessionValidator::class)]
final class ExpenseEditSessionValidatorTest extends TestCase
{
    private ExpenseEditSessionValidator $validator;

    #[\Override]
    protected function setUp(): void
    {
        $this->validator = new ExpenseEditSessionValidator(
            new ExpenseAmountValidator(),
            new ExpenseAllocationCountValidator(),
            new ExpenseAllocationValidator(),
        );
    }

    public function testAcceptsMatchingValidAllocations(): void
    {
        self::assertTrue($this->validator->isReadyToSave($this->session('20.00', '20.00')));
    }

    public function testRejectsAllocationMismatchAndIncompleteRow(): void
    {
        self::assertFalse($this->validator->isReadyToSave($this->session('20.00', '19.99')));
        self::assertFalse($this->validator->isReadyToSave($this->session('20.00', null)));
    }

    public function testRejectsNonPositiveAllocationEvenWhenRowsReconcile(): void
    {
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: ExpenseId::generate(),
            storeId: StoreId::generate(),
            storeName: 'Market',
            amount: '20.00',
            currency: 'EUR',
            purchaseDate: new DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            allocations: [
                new ExpenseEditAllocation(CategoryId::generate(), 'Negative', '-1.00'),
                new ExpenseEditAllocation(CategoryId::generate(), 'Positive', '21.00'),
            ],
        );

        self::assertFalse($this->validator->isReadyToSave($session));
    }

    public function testRejectsUnsupportedCurrencyAndAmountAboveConfiguredMaximum(): void
    {
        self::assertFalse($this->validator->isReadyToSave($this->session('20.00', '20.00', 'ZZZ')));
        self::assertFalse($this->validator->isReadyToSave($this->session('100000001.00', '100000001.00')));
    }

    private function session(string $amount, ?string $allocationAmount, string $currency = 'EUR'): ExpenseEditSession
    {
        return new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: ExpenseId::generate(),
            storeId: StoreId::generate(),
            storeName: 'Market',
            amount: $amount,
            currency: $currency,
            purchaseDate: new DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            allocations: [new ExpenseEditAllocation(CategoryId::generate(), 'Groceries', $allocationAmount)],
        );
    }
}

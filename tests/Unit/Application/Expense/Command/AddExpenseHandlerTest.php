<?php

namespace App\Tests\Unit\Application\Expense\Command;

use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Application\Api\ExchangeRateReadModel;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\AddExpenseHandler;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\Entity\Expense;
use App\Expense\Domain\Entity\ExpenseAllocation;
use App\Expense\Domain\Entity\ExpenseCategory;
use App\Expense\Domain\Entity\ExpenseStore;
use App\Expense\Domain\Entity\ExpenseConversion;
use App\Expense\Domain\Exception\CategoryNotFoundException;
use App\Expense\Domain\Exception\StoreNotFoundException;
use App\Expense\Domain\Repository\CategoryRepositoryInterface;
use App\Expense\Domain\Repository\ExpenseRepositoryInterface;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Expense\Domain\Repository\ExpenseConversionRepositoryInterface;
use App\Expense\Domain\Repository\StoreRepositoryInterface;
use App\Expense\Domain\Entity\ExpenseSaveAttempt;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptId;
use DateTimeImmutable;
use DateTimeZone;
use App\Family\Domain\Entity\Family;
use App\Expense\Application\Family\ExpenseFamilyWriteSettings;
use App\Expense\Application\Family\ExpenseFamilyWriteSettingsProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(AddExpenseHandler::class)]
final class AddExpenseHandlerTest extends TestCase
{
    private ExpenseRepositoryInterface&MockObject $expenseRepository;
    private StoreRepositoryInterface&MockObject $storeRepository;
    private CategoryRepositoryInterface&MockObject $categoryRepository;
    private ExpenseSaveAttemptRepositoryInterface&MockObject $saveAttemptRepository;
    private ExpenseConversionRepositoryInterface&MockObject $conversionRepository;
    private ExpenseFamilyWriteSettingsProviderInterface&MockObject $familyWriteSettingsProvider;
    private MockObject $authorization;
    private AddExpenseHandler $handler;

    private FamilyId $familyId;
    private Family $familyEntity;
    private UserId $userId;
    private StoreId $storeId;
    private CategoryId $categoryId;
    private ExpenseStore $store;
    private ExpenseCategory $category;

    #[\Override]
    protected function setUp(): void
    {
        $this->familyId = FamilyId::generate();
        $this->userId = UserId::generate();
        $this->storeId = StoreId::generate();
        $this->categoryId = CategoryId::generate();
        $this->familyEntity = $this->family('PLN');
        $this->expenseRepository = $this->createMock(ExpenseRepositoryInterface::class);
        $this->storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $this->categoryRepository = $this->createMock(CategoryRepositoryInterface::class);
        $this->saveAttemptRepository = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $this->conversionRepository = $this->createMock(ExpenseConversionRepositoryInterface::class);
        $this->familyWriteSettingsProvider = $this->createMock(ExpenseFamilyWriteSettingsProviderInterface::class);
        $this->familyWriteSettingsProvider->method('findForUser')
            ->willReturnCallback(fn(): ExpenseFamilyWriteSettings => new ExpenseFamilyWriteSettings(
                $this->familyEntity->getReportingCurrency(),
                $this->familyEntity->getTimezone(),
                $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            ));
        $this->authorization = $this->createMock(ExpenseAuthorizationService::class);

        $this->handler = new AddExpenseHandler(
            $this->expenseRepository,
            $this->storeRepository,
            $this->categoryRepository,
            new ExpenseAmountValidator(),
            new ExpenseAllocationCountValidator(),
            $this->authorization,
            $this->saveAttemptRepository,
            $this->conversionRepository,
            $this->familyWriteSettingsProvider,
            new ExpenseConversionCalculator(),
            $this->createMock(CommandExecutionStoreInterface::class),
        );

        $this->store = new ExpenseStore($this->storeId, 'Aldi', $this->familyId);
        $this->category = new ExpenseCategory($this->categoryId, 'Food', $this->familyId);
    }

    #[Test]
    public function testCreateExpenseSuccessfully(): void
    {
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->with($this->storeId, $this->familyId)
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->with($this->categoryId, $this->familyId)
            ->willReturn($this->category);

        $this->expenseRepository->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(Expense::class));

        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.50',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100.50'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $expense = ($this->handler)($command);

        $this->assertInstanceOf(Expense::class, $expense);
        $this->assertSame($this->familyId, $expense->getFamilyId());
        $this->assertSame($this->userId, $expense->getAuthorUserId());
        $this->assertSame('Aldi', $expense->getStore()->getName());
        $this->assertCount(1, $expense->getAllocations());
    }

    #[Test]
    public function testPersistsManualConversionWithExpense(): void
    {
        $this->familyEntity = $this->family('USD');
        $this->storeRepository->method('findById')->willReturn($this->store);
        $this->categoryRepository->method('findById')->willReturn($this->category);
        $this->expenseRepository->expects(self::once())->method('save')->with(self::isInstanceOf(Expense::class));
        $this->conversionRepository->expects(self::once())
            ->method('saveNewVersion')
            ->with(self::callback(static function ($conversion): bool {
                return (string) $conversion->getSourceCurrency() === 'PLN'
                    && (string) $conversion->getTargetCurrency() === 'USD'
                    && $conversion->getConvertedAmount()->toDecimalString() === '404.01'
                    && (string) $conversion->getRateUsed() === '4.02'
                    && $conversion->getRateType()->value === 'manual';
            }))
            ->willReturnCallback(static fn(ExpenseConversion $conversion): ExpenseConversion => $conversion);

        $purchaseDate = new DateTimeImmutable('2026-01-15 00:00:00', new DateTimeZone('UTC'));
        $conversion = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('4.02'),
            $purchaseDate,
        );
        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.50',
            currency: 'PLN',
            allocations: [new AllocationItem($this->categoryId, '100.50')],
            purchaseDate: $purchaseDate,
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
            conversion: $conversion,
        );

        $expense = ($this->handler)($command);

        self::assertSame($this->familyId, $expense->getFamilyId());
    }

    #[Test]
    public function testPersistsAutomaticConversionWithExpense(): void
    {
        $this->familyEntity = $this->family('USD');
        $this->storeRepository->method('findById')->willReturn($this->store);
        $this->categoryRepository->method('findById')->willReturn($this->category);
        $date = new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC'));
        $rate = ExchangeRate::create(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('0.25'),
            $date,
            $date,
            null,
            'nbp',
            'frankfurter',
            $date,
        );
        $snapshot = ExpenseConversionSnapshot::automatic(
            ExchangeRateReadModel::fromExchangeRate($rate),
            $date,
            'nbp',
            false,
            true,
        );
        $this->conversionRepository->expects(self::once())
            ->method('saveNewVersion')
            ->with(self::callback(static fn(ExpenseConversion $conversion): bool
                => $conversion->getRateType()->value === 'automatic'
                    && $conversion->getExchangeRateId() !== null
                    && $conversion->getConvertedAmount()->toDecimalString() === '25.13'))
            ->willReturnCallback(static fn(ExpenseConversion $conversion): ExpenseConversion => $conversion);

        ($this->handler)(new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.50',
            currency: 'PLN',
            allocations: [new AllocationItem($this->categoryId, '100.50')],
            purchaseDate: $date,
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
            conversion: $snapshot,
            conversionRequestedProvider: 'nbp',
        ));
    }

    #[Test]
    public function testRejectsExpenseWhenFamilySettingsChangedBeforeSaving(): void
    {
        $this->familyEntity = $this->family('EUR');
        $conversion = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('4.02'),
            new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC')),
        );
        $this->conversionRepository->expects(self::never())->method('saveNewVersion');

        try {
            ($this->handler)(new AddExpenseCommand(
                familyId: $this->familyId,
                userId: $this->userId,
                storeId: $this->storeId,
                amount: '100.50',
                currency: 'PLN',
                allocations: [new AllocationItem($this->categoryId, '100.50')],
                purchaseDate: new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC')),
                expectedReportingCurrency: 'USD',
                expectedProvider: null,
                expectedTimezone: 'UTC',
                conversion: $conversion,
            ));
            self::fail('Expected a family-settings change to reject the expense.');
        } catch (\App\Expense\Domain\Exception\InvalidExpenseConversionException $exception) {
            self::assertSame(
                \App\Expense\Domain\Exception\ExpenseConversionValidationError::REPORTING_CURRENCY_CHANGED,
                $exception->reason,
            );
        }
    }

    #[Test]
    public function testRequiresExplicitRateOrSkipWhenCurrenciesDiffer(): void
    {
        $this->familyEntity = $this->family('USD');

        try {
            ($this->handler)($this->createValidCommand());
            self::fail('Expected conversion to be required for different currencies.');
        } catch (\App\Expense\Domain\Exception\InvalidExpenseConversionException $exception) {
            self::assertSame(
                \App\Expense\Domain\Exception\ExpenseConversionValidationError::RATE_REQUIRED,
                $exception->reason,
            );
        }
    }

    private function family(string $reportingCurrency): Family
    {
        return Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString($reportingCurrency),
            id: $this->familyId,
        );
    }

    #[Test]
    public function testRetryWithCompletedIdempotencyKeyReturnsTheCommittedExpense(): void
    {
        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.50',
            currency: 'PLN',
            allocations: [new AllocationItem($this->categoryId, '100.50')],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
            idempotencyKey: 'fixed-save-key',
        );
        $attempt = ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $this->userId,
            $this->familyId,
            'fixed-save-key',
            new DateTimeImmutable(),
            $command->snapshot(),
        );
        $expenseId = \App\Core\Domain\ValueObject\ExpenseId::generate();
        $attempt->markCompleted($expenseId, new DateTimeImmutable());
        $expense = Expense::create(
            $this->familyId,
            $this->userId,
            $this->store,
            MoneyAmount::fromDecimal('100.50', CurrencyCode::fromString('PLN')),
            new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            [new ExpenseAllocation($this->category, MoneyAmount::fromDecimal('100.50', CurrencyCode::fromString('PLN')))],
            $expenseId,
            new DateTimeImmutable('2026-01-16 12:00:00', new DateTimeZone('UTC')),
        );
        $this->saveAttemptRepository->expects(self::once())
            ->method('findByIdempotencyKeyForUpdate')
            ->with('fixed-save-key', $this->familyId)
            ->willReturn($attempt);
        $this->expenseRepository->expects(self::once())
            ->method('findByIdAndFamily')
            ->with($expenseId, $this->familyId)
            ->willReturn($expense);
        $this->expenseRepository->expects(self::never())->method('save');
        $this->storeRepository->expects(self::never())->method('findById');

        self::assertSame($expense, ($this->handler)($command));
    }

    #[Test]
    public function testCreateExpenseWithMultipleAllocations(): void
    {
        $category2 = new ExpenseCategory(CategoryId::generate(), 'Transport', $this->familyId);

        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->exactly(2))
            ->method('findById')
            ->willReturnOnConsecutiveCalls($this->category, $category2);

        $this->expenseRepository->expects($this->once())
            ->method('save');

        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '60.00'),
                new AllocationItem($category2->getId(), '40.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $expense = ($this->handler)($command);

        $this->assertCount(2, $expense->getAllocations());
    }

    #[Test]
    public function testRejectsMoreAllocationsThanConfiguredLimit(): void
    {
        $this->storeRepository->expects($this->never())->method('findById');
        $this->categoryRepository->expects($this->never())->method('findById');
        $this->expenseRepository->expects($this->never())->method('save');

        $allocations = [];
        for ($index = 0; $index < 21; $index++) {
            $allocations[] = new AllocationItem(CategoryId::generate(), '1.00');
        }
        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '21.00',
            currency: 'PLN',
            allocations: $allocations,
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('expense_allocation_limit_exceeded');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsNonMember(): void
    {
        $this->authorization->expects($this->once())
            ->method('assertMember')
            ->willThrowException(NotFamilyMemberException::forFamily((string) $this->familyId, (string) $this->userId));

        $command = $this->createValidCommand();

        $this->expectException(NotFamilyMemberException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsStoreNotFound(): void
    {
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn(null);

        $command = $this->createValidCommand();

        $this->expectException(StoreNotFoundException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsCategoryNotFound(): void
    {
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->willReturn(null);

        $command = $this->createValidCommand();

        $this->expectException(CategoryNotFoundException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsUnsupportedCurrency(): void
    {
        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.50',
            currency: 'XXX',
            allocations: [
                new AllocationItem($this->categoryId, '100.50'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('An invalid value was provided for a domain field: currency_code_unsupported');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsZeroAmount(): void
    {
        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '0.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '0.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('An invalid value was provided for a domain field: money_amount_not_positive');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsAmountAboveConfiguredMaximum(): void
    {
        $this->storeRepository->expects($this->never())->method('findById');
        $this->categoryRepository->expects($this->never())->method('findById');
        $this->expenseRepository->expects($this->never())->method('save');

        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100000001',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100000001'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('An invalid value was provided for a domain field: money_amount_too_large');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsFuturePurchaseDate(): void
    {
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->category);

        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.50',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100.50'),
            ],
            purchaseDate: new DateTimeImmutable('2099-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('An invalid value was provided for a domain field: purchase_date_in_future');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsEmptyAllocations(): void
    {
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.50',
            currency: 'PLN',
            allocations: [],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsMismatchedAllocationSum(): void
    {
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->category);

        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '50.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsExcessAllocationSum(): void
    {
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->category);

        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '150.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsNonPositiveAllocation(): void
    {
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->category);

        $command = new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '-10.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('An invalid value was provided for a domain field: money_amount_not_positive');
        ($this->handler)($command);
    }

    private function createValidCommand(): AddExpenseCommand
    {
        return new AddExpenseCommand(
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.50',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100.50'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedReportingCurrency: (string) $this->familyEntity->getReportingCurrency(),
            expectedProvider: $this->familyEntity->getDefaultExchangeRateProvider()?->id,
            expectedTimezone: (string) $this->familyEntity->getTimezone(),
        );
    }
}

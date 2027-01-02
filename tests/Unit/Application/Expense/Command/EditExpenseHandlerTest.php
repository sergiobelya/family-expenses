<?php

namespace App\Tests\Unit\Application\Expense\Command;

use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\Command\EditExpenseCommand;
use App\Expense\Application\Command\EditExpenseHandler;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\Entity\Expense;
use App\Expense\Domain\Entity\ExpenseAllocation;
use App\Expense\Domain\Entity\ExpenseCategory;
use App\Expense\Domain\Entity\ExpenseStore;
use App\Expense\Domain\Entity\ExpenseConversion;
use App\Expense\Domain\Exception\CategoryNotFoundException;
use App\Expense\Domain\Exception\ExpenseNotFoundException;
use App\Expense\Domain\Exception\ExpenseNotAuthorException;
use App\Expense\Domain\Exception\ExpenseRevisionConflictException;
use App\Expense\Domain\Exception\ExpenseConversionValidationError;
use App\Expense\Domain\Exception\InvalidExpenseConversionException;
use App\Expense\Domain\Exception\StoreNotFoundException;
use App\Expense\Domain\Repository\CategoryRepositoryInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Expense\Domain\Repository\ExpenseRepositoryInterface;
use App\Expense\Domain\Repository\ExpenseConversionRepositoryInterface;
use App\Expense\Domain\Repository\StoreRepositoryInterface;
use App\Expense\Application\Family\ExpenseFamilyWriteSettings;
use App\Expense\Application\Family\ExpenseFamilyWriteSettingsProviderInterface;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(EditExpenseHandler::class)]
final class EditExpenseHandlerTest extends TestCase
{
    private ExpenseRepositoryInterface&MockObject $expenseRepository;
    private StoreRepositoryInterface&MockObject $storeRepository;
    private CategoryRepositoryInterface&MockObject $categoryRepository;
    private ExpenseConversionRepositoryInterface&MockObject $conversionRepository;
    private ExpenseFamilyWriteSettingsProviderInterface&MockObject $familyWriteSettingsProvider;
    private MockObject $authorization;
    private EditExpenseHandler $handler;

    private FamilyId $familyId;
    private UserId $userId;
    private UserId $otherUserId;
    private StoreId $storeId;
    private CategoryId $categoryId;
    private ExpenseStore $store;
    private ExpenseCategory $category;
    private Expense $expense;
    private string $familyProvider = 'nbp';

    #[\Override]
    protected function setUp(): void
    {
        $this->expenseRepository = $this->createMock(ExpenseRepositoryInterface::class);
        $this->storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $this->categoryRepository = $this->createMock(CategoryRepositoryInterface::class);
        $this->conversionRepository = $this->createMock(ExpenseConversionRepositoryInterface::class);
        $this->familyWriteSettingsProvider = $this->createMock(ExpenseFamilyWriteSettingsProviderInterface::class);
        $this->authorization = $this->createMock(ExpenseAuthorizationService::class);

        $this->familyId = FamilyId::generate();
        $this->userId = UserId::generate();
        $this->otherUserId = UserId::generate();
        $this->storeId = StoreId::generate();
        $this->categoryId = CategoryId::generate();
        $this->familyWriteSettingsProvider->method('findForUser')
            ->willReturnCallback(fn(): ExpenseFamilyWriteSettings => new ExpenseFamilyWriteSettings(
                CurrencyCode::fromString('PLN'),
                Timezone::fromString('UTC'),
                $this->familyProvider,
            ));

        $this->store = new ExpenseStore($this->storeId, 'Aldi', $this->familyId);
        $this->category = new ExpenseCategory($this->categoryId, 'Food', $this->familyId);

        $this->expense = Expense::create(
            familyId: $this->familyId,
            authorUserId: $this->userId,
            store: $this->store,
            amount: \App\Core\Domain\ValueObject\MoneyAmount::fromDecimal('100.00', \App\Core\Domain\ValueObject\CurrencyCode::fromString('PLN')),
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            allocations: [
                new ExpenseAllocation($this->category, \App\Core\Domain\ValueObject\MoneyAmount::fromDecimal('100.00', \App\Core\Domain\ValueObject\CurrencyCode::fromString('PLN'))),
            ],
            now: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
        );

        $this->handler = new EditExpenseHandler(
            $this->expenseRepository,
            $this->storeRepository,
            $this->categoryRepository,
            new ExpenseAllocationCountValidator(),
            new ExpenseAmountValidator(),
            $this->authorization,
            $this->conversionRepository,
            $this->familyWriteSettingsProvider,
            new ExpenseConversionCalculator(),
        );
    }

    #[Test]
    public function testEditExpenseSuccessfully(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with($this->expense->getId(), $this->familyId)
            ->willReturn($this->expense);

        $newStore = new ExpenseStore(StoreId::generate(), 'Lidl', $this->familyId);
        $newCategory = new ExpenseCategory(CategoryId::generate(), 'Drinks', $this->familyId);

        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->with($newStore->getId(), $this->familyId)
            ->willReturn($newStore);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->with($newCategory->getId(), $this->familyId)
            ->willReturn($newCategory);

        $this->expenseRepository->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(Expense::class));
        $this->conversionRepository->expects($this->once())->method('supersedeAllActiveForExpense');
        $this->conversionRepository->expects($this->never())->method('saveNewVersion');

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $newStore->getId(),
            amount: '200.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($newCategory->getId(), '200.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-02-01 10:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $editedExpense = ($this->handler)($command);

        $this->assertInstanceOf(Expense::class, $editedExpense);
        $this->assertSame('Lidl', $editedExpense->getStore()->getName());
        $this->assertCount(1, $editedExpense->getAllocations());
    }

    #[Test]
    public function testRejectsStaleExpenseVersionBeforeMutatingIt(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with($this->expense->getId(), $this->familyId)
            ->willReturn($this->expense);
        $this->expenseRepository->expects($this->never())->method('save');
        $this->conversionRepository->expects($this->never())->method('supersedeAllActiveForExpense');

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [new AllocationItem($this->categoryId, '100.00')],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion() + 1,
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(ExpenseRevisionConflictException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsFamilySettingsChangedBeforeSaving(): void
    {
        $this->expenseRepository->method('findByIdAndFamily')->willReturn($this->expense);
        $this->familyProvider = 'ecb';
        $this->expenseRepository->expects($this->never())->method('save');
        $this->conversionRepository->expects($this->never())->method('supersedeAllActiveForExpense');
        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [new AllocationItem($this->categoryId, '100.00')],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        try {
            ($this->handler)($command);
            self::fail('Expected family-settings conflict.');
        } catch (InvalidExpenseConversionException $exception) {
            self::assertSame(ExpenseConversionValidationError::FAMILY_SETTINGS_CHANGED, $exception->reason);
        }
    }

    #[Test]
    public function testAllowsExplicitSaveWithoutConversionAfterUnavailableRate(): void
    {
        $this->expenseRepository->method('findByIdAndFamily')->willReturn($this->expense);
        $this->storeRepository->method('findById')->willReturn($this->store);
        $this->categoryRepository->method('findById')->willReturn($this->category);
        $this->expenseRepository->expects($this->once())->method('save');
        $this->conversionRepository->expects($this->once())->method('supersedeAllActiveForExpense');
        $this->conversionRepository->expects($this->never())->method('saveNewVersion');
        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '10.00',
            currency: 'EUR',
            allocations: [new AllocationItem($this->categoryId, '10.00')],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
            saveWithoutConversion: true,
        );

        ($this->handler)($command);

        self::assertSame('EUR', (string) $this->expense->getAmount()->getCurrency());
    }

    #[Test]
    public function testPersistsConversionWithEditedExpenseAndRecalculatesCurrentAmount(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->willReturn($this->expense);
        $this->storeRepository->method('findById')->willReturn($this->store);
        $this->categoryRepository->method('findById')->willReturn($this->category);
        $this->expenseRepository->expects($this->once())->method('save');
        $this->conversionRepository->expects($this->once())
            ->method('supersedeAllActiveForExpense')
            ->with($this->familyId, $this->expense->getId(), self::isInstanceOf(DateTimeImmutable::class));
        $this->conversionRepository->expects($this->once())
            ->method('saveNewVersion')
            ->willReturnCallback(static function (ExpenseConversion $conversion): ExpenseConversion {
                self::assertSame('40', $conversion->getConvertedAmount()->toDecimalString());
                self::assertSame('EUR', (string) $conversion->getSourceCurrency());
                self::assertSame('PLN', (string) $conversion->getTargetCurrency());

                return $conversion;
            });

        $date = new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC'));
        $snapshot = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateValue::fromString('4'),
            $date,
        );
        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '10.00',
            currency: 'EUR',
            allocations: [new AllocationItem($this->categoryId, '10.00')],
            purchaseDate: $date,
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
            conversion: $snapshot,
        );

        ($this->handler)($command);

        self::assertSame('10', $this->expense->getAmount()->toDecimalString());
        self::assertSame('EUR', (string) $this->expense->getAmount()->getCurrency());
    }

    #[Test]
    public function testRejectsMoreAllocationsThanConfiguredLimit(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with($this->expense->getId(), $this->familyId)
            ->willReturn($this->expense);
        $this->storeRepository->expects($this->never())->method('findById');
        $this->categoryRepository->expects($this->never())->method('findById');
        $this->expenseRepository->expects($this->never())->method('save');

        $allocations = [];
        for ($index = 0; $index < 21; $index++) {
            $allocations[] = new AllocationItem(CategoryId::generate(), '1.00');
        }
        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '21.00',
            currency: 'PLN',
            allocations: $allocations,
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('expense_allocation_limit_exceeded');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsAmountWithExcessPrecisionBeforeRepositoryLookups(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with($this->expense->getId(), $this->familyId)
            ->willReturn($this->expense);
        $this->storeRepository->expects($this->never())->method('findById');
        $this->categoryRepository->expects($this->never())->method('findById');
        $this->expenseRepository->expects($this->never())->method('save');

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.001',
            currency: 'PLN',
            allocations: [new AllocationItem($this->categoryId, '100.00')],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(InvalidValueException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsNonMember(): void
    {
        $this->authorization->expects($this->once())
            ->method('assertMember')
            ->willThrowException(NotFamilyMemberException::forFamily((string) $this->familyId, (string) $this->userId));

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(NotFamilyMemberException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsExpenseNotFound(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with(self::anything(), $this->familyId)
            ->willReturn(null);

        $command = new EditExpenseCommand(
            expenseId: ExpenseId::generate(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(ExpenseNotFoundException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsNonAuthor(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with($this->expense->getId(), $this->familyId)
            ->willReturn($this->expense);

        $this->authorization->expects($this->once())
            ->method('assertAuthor')
            ->willThrowException(new ExpenseNotAuthorException((string) $this->expense->getId(), (string) $this->otherUserId));

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->otherUserId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(ExpenseNotAuthorException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsStoreNotFound(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with(self::anything(), $this->familyId)
            ->willReturn($this->expense);

        $unknownStoreId = StoreId::generate();
        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->with($unknownStoreId, $this->familyId)
            ->willReturn(null);

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $unknownStoreId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(StoreNotFoundException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsCategoryNotFound(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with(self::anything(), $this->familyId)
            ->willReturn($this->expense);

        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $unknownCategoryId = CategoryId::generate();
        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->with($unknownCategoryId, $this->familyId)
            ->willReturn(null);

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($unknownCategoryId, '100.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(CategoryNotFoundException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsUnsupportedCurrency(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with(self::anything(), $this->familyId)
            ->willReturn($this->expense);

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'XXX',
            allocations: [
                new AllocationItem($this->categoryId, '100.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('An invalid value was provided for a domain field: currency_code_unsupported');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsZeroAmount(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with(self::anything(), $this->familyId)
            ->willReturn($this->expense);

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '0.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '0.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('An invalid value was provided for a domain field: money_amount_not_positive');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsFutureDate(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with(self::anything(), $this->familyId)
            ->willReturn($this->expense);

        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->category);

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '100.00'),
            ],
            purchaseDate: new DateTimeImmutable('2099-01-01 00:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage('An invalid value was provided for a domain field: purchase_date_in_future');
        ($this->handler)($command);
    }

    #[Test]
    public function testRejectsMismatchedAllocations(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with(self::anything(), $this->familyId)
            ->willReturn($this->expense);

        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->category);

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '100.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '50.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $this->expectException(InvalidValueException::class);
        ($this->handler)($command);
    }

    #[Test]
    public function testEditWithMultipleAllocations(): void
    {
        $this->expenseRepository->expects($this->once())
            ->method('findByIdAndFamily')
            ->with(self::anything(), $this->familyId)
            ->willReturn($this->expense);

        $category2 = new ExpenseCategory(CategoryId::generate(), 'Transport', $this->familyId);

        $this->storeRepository->expects($this->once())
            ->method('findById')
            ->willReturn($this->store);

        $this->categoryRepository->expects($this->exactly(2))
            ->method('findById')
            ->willReturnOnConsecutiveCalls($this->category, $category2);

        $this->expenseRepository->expects($this->once())
            ->method('save');

        $command = new EditExpenseCommand(
            expenseId: $this->expense->getId(),
            familyId: $this->familyId,
            userId: $this->userId,
            storeId: $this->storeId,
            amount: '200.00',
            currency: 'PLN',
            allocations: [
                new AllocationItem($this->categoryId, '120.00'),
                new AllocationItem($category2->getId(), '80.00'),
            ],
            purchaseDate: new DateTimeImmutable('2026-02-01 10:00:00', new DateTimeZone('UTC')),
            expectedVersion: $this->expense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            expectedProvider: 'nbp',
            expectedTimezone: Timezone::fromString('UTC'),
        );

        $editedExpense = ($this->handler)($command);

        $this->assertCount(2, $editedExpense->getAllocations());
    }
}

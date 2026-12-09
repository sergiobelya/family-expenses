<?php

namespace App\Tests\Unit\Application\Expense\Query;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\PaginationRequest;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Query\ExpenseConversionView;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Query\ExpenseHistoryMapper;
use App\Expense\Application\Query\ExpenseHistoryPageMapper;
use App\Expense\Application\Query\ExpenseHistoryReadRepositoryInterface;
use App\Expense\Application\Query\ExpenseHistoryFiltersFactory;
use App\Expense\Application\Query\GetExpenseDetailsHandler;
use App\Expense\Application\Query\GetExpenseDetailsQuery;
use App\Expense\Application\Query\GetExpenseHistoryHandler;
use App\Expense\Application\Query\GetExpenseHistoryQuery;
use App\Expense\Application\Query\SearchExpensesHandler;
use App\Expense\Application\Query\SearchExpensesQuery;
use App\Expense\Application\Query\SearchExpensesQueryValidator;
use App\Expense\Domain\Entity\Expense;
use App\Expense\Domain\Entity\ExpenseAllocation;
use App\Expense\Domain\Entity\ExpenseCategory;
use App\Expense\Domain\Entity\ExpenseConversion;
use App\Expense\Domain\Entity\ExpenseStore;
use App\Expense\Domain\Exception\ExpenseNotFoundException;
use App\Expense\Domain\Repository\ExpenseRepositoryInterface;
use App\Expense\Domain\Repository\ExpenseConversionRepositoryInterface;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExpenseHistoryQueryHandlersTest extends TestCase
{
    public function testHistoryChecksMembershipAndMapsFamilyScopedPage(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $expense = $this->createExpense($familyId, $userId);
        $repository = $this->createMock(ExpenseHistoryReadRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('paginate')
            ->with(
                $familyId,
                $userId,
                new PaginationRequest(10, 'cursor-in'),
                self::callback(static fn(ExpenseHistoryFilters $filters): bool
                    => $filters->fingerprint() === (new ExpenseHistoryFilters())->fingerprint()),
                true,
            )
            ->willReturn(new PaginationPage([$expense], 3, 10, true, true, 'cursor-prev', 'cursor-next', 25));
        $authorization = $this->createAuthorization($familyId, $userId);

        $page = (new GetExpenseHistoryHandler(
            $repository,
            $authorization,
            new ExpenseHistoryPageMapper(new ExpenseHistoryMapper()),
        ))(new GetExpenseHistoryQuery($familyId, $userId, 10, 'cursor-in', true));

        self::assertSame(25, $page->totalCount);
        self::assertSame(3, $page->pageNumber);
        self::assertSame('cursor-prev', $page->previousCursor);
        self::assertSame('cursor-next', $page->nextCursor);
        self::assertCount(1, $page->items);
        self::assertSame('Aldi', $page->items[0]->storeName);
        self::assertCount(1, $page->items[0]->allocations);
    }

    public function testDetailsChecksMembershipAndReportsAuthor(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $expense = $this->createExpense($familyId, $userId);
        $repository = $this->createMock(ExpenseRepositoryInterface::class);
        $conversionRepository = $this->createMock(ExpenseConversionRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findByIdAndFamily')
            ->with($expense->getId(), $familyId)
            ->willReturn($expense);
        $conversionRepository->expects(self::never())->method('findLatestApplicable');

        $details = (new GetExpenseDetailsHandler(
            $repository,
            $conversionRepository,
            $this->createAuthorization($familyId, $userId),
            new ExpenseHistoryMapper(),
        ))(new GetExpenseDetailsQuery($expense->getId(), $familyId, $userId, CurrencyCode::fromString('PLN')));

        self::assertTrue($details->isAuthor);
        self::assertSame('Aldi', $details->storeName);
        self::assertCount(1, $details->allocations);
        self::assertNull($details->conversion);
    }

    public function testDetailsLoadsLatestConversionForCurrentReportingCurrency(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $expense = $this->createExpense($familyId, $userId);
        $conversion = $this->createConversion($familyId, $expense->getId());
        $expenseRepository = $this->createMock(ExpenseRepositoryInterface::class);
        $expenseRepository->expects(self::once())
            ->method('findByIdAndFamily')
            ->with($expense->getId(), $familyId)
            ->willReturn($expense);
        $conversionRepository = $this->createMock(ExpenseConversionRepositoryInterface::class);
        $conversionRepository->expects(self::once())
            ->method('findLatestApplicable')
            ->with(
                $familyId,
                $expense->getId(),
                CurrencyCode::fromString('PLN'),
                CurrencyCode::fromString('USD'),
            )
            ->willReturn($conversion);

        $details = (new GetExpenseDetailsHandler(
            $expenseRepository,
            $conversionRepository,
            $this->createAuthorization($familyId, $userId),
            new ExpenseHistoryMapper(),
        ))(new GetExpenseDetailsQuery(
            $expense->getId(),
            $familyId,
            $userId,
            CurrencyCode::fromString('USD'),
        ));

        self::assertInstanceOf(ExpenseConversionView::class, $details->conversion);
        self::assertSame('PLN', $details->conversion->sourceCurrency);
        self::assertSame('USD', $details->conversion->targetCurrency);
        self::assertSame('1.2345', $details->conversion->rate);
        self::assertSame('154.94', $details->conversion->convertedAmount);
        self::assertSame('ECB', $details->conversion->provider);
    }

    public function testDetailsLeavesConversionUnavailableWhenNoSavedConversionApplies(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $expense = $this->createExpense($familyId, $userId);
        $expenseRepository = $this->createMock(ExpenseRepositoryInterface::class);
        $expenseRepository->method('findByIdAndFamily')->willReturn($expense);
        $conversionRepository = $this->createMock(ExpenseConversionRepositoryInterface::class);
        $conversionRepository->expects(self::once())
            ->method('findLatestApplicable')
            ->with($familyId, $expense->getId(), CurrencyCode::fromString('PLN'), CurrencyCode::fromString('USD'))
            ->willReturn(null);

        $details = (new GetExpenseDetailsHandler(
            $expenseRepository,
            $conversionRepository,
            $this->createAuthorization($familyId, $userId),
            new ExpenseHistoryMapper(),
        ))(new GetExpenseDetailsQuery(
            $expense->getId(),
            $familyId,
            $userId,
            CurrencyCode::fromString('USD'),
        ));

        self::assertNull($details->conversion);
    }

    public function testDetailsReturnsNotFoundAfterFamilyScopedLookup(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $expenseId = \App\Core\Domain\ValueObject\ExpenseId::generate();
        $repository = $this->createMock(ExpenseRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findByIdAndFamily')
            ->with($expenseId, $familyId)
            ->willReturn(null);

        $this->expectException(ExpenseNotFoundException::class);
        (new GetExpenseDetailsHandler(
            $repository,
            $this->createMock(ExpenseConversionRepositoryInterface::class),
            $this->createAuthorization($familyId, $userId),
            new ExpenseHistoryMapper(),
        ))(new GetExpenseDetailsQuery($expenseId, $familyId, $userId, CurrencyCode::fromString('PLN')));
    }

    public function testSearchDelegatesOriginalCurrencyAndFamilyScopedFilters(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $storeIds = [StoreId::generate(), StoreId::generate()];
        $categoryIds = [CategoryId::generate(), CategoryId::generate()];
        $expense = $this->createExpense($familyId, $userId);
        $repository = $this->createMock(ExpenseHistoryReadRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('paginate')
            ->with(
                $familyId,
                $userId,
                new PaginationRequest(20, 'search-cursor'),
                self::callback(fn(ExpenseHistoryFilters $criteria): bool
                    => count($criteria->storeIds) === 2
                    && $criteria->storeIds[0]->equals($storeIds[0])
                    && $criteria->storeIds[1]->equals($storeIds[1])
                    && count($criteria->categoryIds) === 2
                    && $criteria->categoryIds[0]->equals($categoryIds[0])
                    && $criteria->categoryIds[1]->equals($categoryIds[1])
                    && $criteria->currency === 'PLN'
                    && $criteria->amountFromMinorUnits === '1000'
                    && $criteria->amountToMinorUnits === '2000'),
                true,
            )
            ->willReturn(new PaginationPage([$expense], 1, 20, false, false, null, null, 1));

        $page = (new SearchExpensesHandler(
            $repository,
            $this->createAuthorization($familyId, $userId),
            new ExpenseHistoryPageMapper(new ExpenseHistoryMapper()),
            new SearchExpensesQueryValidator(),
            new ExpenseHistoryFiltersFactory(),
        ))(new SearchExpensesQuery(
            familyId: $familyId,
            requestedByUserId: $userId,
            cursorToken: 'search-cursor',
            includeTotalCount: true,
            storeIds: $storeIds,
            categoryIds: $categoryIds,
            amountFromMinorUnits: '1000',
            amountToMinorUnits: '2000',
            currency: 'pln',
        ));

        self::assertSame(1, $page->totalCount);
    }

    public function testSearchRejectsIncompleteAndReversedRanges(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $repository = $this->createMock(ExpenseHistoryReadRepositoryInterface::class);
        $authorization = $this->createAuthorization($familyId, $userId);

        $handler = new SearchExpensesHandler(
            $repository,
            $authorization,
            new ExpenseHistoryPageMapper(new ExpenseHistoryMapper()),
            new SearchExpensesQueryValidator(),
            new ExpenseHistoryFiltersFactory(),
        );

        try {
            $handler(new SearchExpensesQuery(
                familyId: $familyId,
                requestedByUserId: $userId,
                amountFromMinorUnits: '100',
            ));
            self::fail('Expected incomplete range rejection.');
        } catch (InvalidValueException) {
            // The incomplete range is rejected before repository access.
        }

        $this->expectException(InvalidValueException::class);
        $handler(new SearchExpensesQuery(
            familyId: $familyId,
            requestedByUserId: $userId,
            amountFromMinorUnits: '200',
            amountToMinorUnits: '100',
        ));
    }

    public function testSearchRequiresCurrencyAndNumericMinorUnitBounds(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $repository = $this->createMock(ExpenseHistoryReadRepositoryInterface::class);
        $handler = new SearchExpensesHandler(
            $repository,
            $this->createAuthorization($familyId, $userId),
            new ExpenseHistoryPageMapper(new ExpenseHistoryMapper()),
            new SearchExpensesQueryValidator(),
            new ExpenseHistoryFiltersFactory(),
        );

        try {
            $handler(new SearchExpensesQuery(
                familyId: $familyId,
                requestedByUserId: $userId,
                amountFromMinorUnits: '100',
                amountToMinorUnits: '200',
            ));
            self::fail('Expected missing currency rejection.');
        } catch (InvalidValueException) {
            // Currency is required for original-currency amount bounds.
        }

        $this->expectException(InvalidValueException::class);
        $handler(new SearchExpensesQuery(
            familyId: $familyId,
            requestedByUserId: $userId,
            amountFromMinorUnits: 'one',
            amountToMinorUnits: '200',
            currency: 'PLN',
        ));
    }

    private function createAuthorization(FamilyId $familyId, UserId $userId): ExpenseAuthorizationService
    {
        $membership = $this->createMock(FamilyMembershipInterface::class);
        $membership->method('isMember')
            ->with($familyId, $userId)
            ->willReturn(true);

        return new ExpenseAuthorizationService($membership);
    }

    private function createExpense(FamilyId $familyId, UserId $authorUserId): Expense
    {
        $store = new ExpenseStore(StoreId::generate(), 'Aldi', $familyId);
        $category = new ExpenseCategory(CategoryId::generate(), 'Food', $familyId);

        return Expense::create(
            familyId: $familyId,
            authorUserId: $authorUserId,
            store: $store,
            amount: MoneyAmount::fromDecimal('125.50', CurrencyCode::fromString('PLN')),
            purchaseDate: new DateTimeImmutable('2026-12-01 10:00:00'),
            allocations: [
                new ExpenseAllocation(
                    $category,
                    MoneyAmount::fromDecimal('125.50', CurrencyCode::fromString('PLN')),
                ),
            ],
        );
    }

    private function createConversion(FamilyId $familyId, \App\Core\Domain\ValueObject\ExpenseId $expenseId): ExpenseConversion
    {
        return ExpenseConversion::create(
            familyId: $familyId,
            expenseId: $expenseId,
            sourceCurrency: CurrencyCode::fromString('PLN'),
            targetCurrency: CurrencyCode::fromString('USD'),
            exchangeRateId: null,
            rateUsed: ExchangeRateValue::fromString('1.2345'),
            rateDate: new DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')),
            provider: 'ECB',
            requestedProvider: 'ecb',
            providerFallbackUsed: false,
            rateType: ExpenseConversionRateType::AUTOMATIC,
            convertedAmount: MoneyAmount::fromDecimal('154.94', CurrencyCode::fromString('USD')),
            calculatedAt: new DateTimeImmutable('2026-12-02T10:00:00+00:00'),
        );
    }
}

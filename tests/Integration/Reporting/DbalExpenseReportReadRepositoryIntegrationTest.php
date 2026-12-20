<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reporting;

use App\Catalog\Domain\Entity\Category as CatalogCategory;
use App\Catalog\Domain\Entity\Store as CatalogStore;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Domain\Entity\Expense;
use App\Expense\Domain\Entity\ExpenseAllocation;
use App\Expense\Domain\Entity\ExpenseCategory;
use App\Expense\Domain\Entity\ExpenseConversion;
use App\Expense\Domain\Entity\ExpenseStore;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DbalExpenseConversionRepository;
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DoctrineCategoryRepository;
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DoctrineStoreRepository;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Reporting\Infrastructure\Persistence\Doctrine\Repository\DbalExpenseReportReadRepository;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class DbalExpenseReportReadRepositoryIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private EntityManagerInterface $entityManager;

    private FamilyId $firstFamilyId;

    private FamilyId $secondFamilyId;

    private UserId $userId;

    private DbalExpenseReportReadRepository $repository;

    private DbalExpenseConversionRepository $conversionRepository;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('The configured manager is not a Doctrine ORM entity manager.');
        }

        $this->entityManager = $entityManager;
        $this->repository = new DbalExpenseReportReadRepository($entityManager->getConnection());
        $this->conversionRepository = new DbalExpenseConversionRepository(
            $entityManager->getConnection(),
            $entityManager,
        );
        $this->firstFamilyId = FamilyId::generate();
        $this->secondFamilyId = FamilyId::generate();
        $this->userId = UserId::generate();

        $entityManager->persist($this->family($this->firstFamilyId, 'First family'));
        $entityManager->persist($this->family($this->secondFamilyId, 'Second family'));
        $entityManager->persist(User::create(1, id: $this->userId));
        $entityManager->flush();
        $entityManager->clear();
    }

    public function testFindExpensesScopesFamilyAndInclusivePeriodAndLoadsApplicableConversion(): void
    {
        [$firstStore, $firstCategory] = $this->expenseReferences($this->firstFamilyId);
        $startExpense = $this->expense(
            $this->firstFamilyId,
            $firstStore,
            $firstCategory,
            '10.00',
            'USD',
            '2026-03-01 23:59:59',
        );
        $convertedExpense = $this->expense(
            $this->firstFamilyId,
            $firstStore,
            $firstCategory,
            '2.00',
            'EUR',
            '2026-03-02 23:59:59',
        );
        $unconvertedExpense = $this->expense(
            $this->firstFamilyId,
            $firstStore,
            $firstCategory,
            '3.00',
            'GBP',
            '2026-03-02 12:00:00',
        );
        $deletedExpense = $this->expense(
            $this->firstFamilyId,
            $firstStore,
            $firstCategory,
            '4.00',
            'USD',
            '2026-03-02 13:00:00',
        );
        $deletedExpense->softDelete($this->userId, $this->date('2026-03-03 00:00:00'));
        $outsideExpense = $this->expense(
            $this->firstFamilyId,
            $firstStore,
            $firstCategory,
            '5.00',
            'USD',
            '2026-03-03 00:00:00',
        );
        foreach ([$startExpense, $convertedExpense, $unconvertedExpense, $deletedExpense, $outsideExpense] as $expense) {
            $this->entityManager->persist($expense);
        }

        [$otherStore, $otherCategory] = $this->expenseReferences($this->secondFamilyId);
        $otherFamilyExpense = $this->expense(
            $this->secondFamilyId,
            $otherStore,
            $otherCategory,
            '6.00',
            'USD',
            '2026-03-02 10:00:00',
        );
        $this->entityManager->persist($otherFamilyExpense);
        $this->entityManager->flush();

        $conversion = ExpenseConversion::create(
            $this->firstFamilyId,
            $convertedExpense->getId(),
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            null,
            ExchangeRateValue::fromString('1.5'),
            $this->date('2026-03-01'),
            null,
            null,
            false,
            ExpenseConversionRateType::MANUAL,
            MoneyAmount::fromDecimal('3.00', CurrencyCode::fromString('USD')),
            $this->date('2026-03-02 00:00:00'),
        );
        $this->conversionRepository->saveNewVersion($conversion);
        $this->entityManager->clear();

        $expenses = $this->repository->findExpenses(
            $this->firstFamilyId,
            CurrencyCode::fromString('USD'),
            $this->date('2026-03-01'),
            $this->date('2026-03-02'),
        );

        self::assertCount(3, $expenses);
        self::assertSame(
            [
                (string) $startExpense->getId(),
                (string) $unconvertedExpense->getId(),
                (string) $convertedExpense->getId(),
            ],
            array_map(
                static fn(ExpenseReportReadExpense $expense): string => (string) $expense->expenseId,
                $expenses,
            ),
        );
        self::assertNull($expenses[0]->appliedConversion);
        self::assertNull($expenses[1]->appliedConversion);
        self::assertNotNull($expenses[2]->appliedConversion);
        self::assertSame('300', $expenses[2]->appliedConversion->convertedAmountMinorUnits);
        self::assertSame('1.5', $expenses[2]->appliedConversion->rateUsed);
        self::assertCount(1, $expenses[0]->allocations);
        self::assertSame('Market', $expenses[0]->storeName);
        self::assertSame('Groceries', $expenses[0]->allocations[0]->categoryName);
    }

    private function family(FamilyId $familyId, string $name): Family
    {
        return Family::create(
            name: $name,
            timezone: Timezone::fromString('UTC'),
            defaultExpenseCurrency: CurrencyCode::fromString('USD'),
            reportingCurrency: CurrencyCode::fromString('USD'),
            id: $familyId,
        );
    }

    /** @return array{ExpenseStore, ExpenseCategory} */
    private function expenseReferences(FamilyId $familyId): array
    {
        $store = CatalogStore::create($familyId, StoreName::fromString('Market'), $this->userId);
        $category = CatalogCategory::create($familyId, 'Groceries', $this->userId);
        $this->entityManager->persist($store);
        $this->entityManager->persist($category);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $expenseStore = (new DoctrineStoreRepository($this->entityManager))->findById($store->getId(), $familyId);
        $expenseCategory = (new DoctrineCategoryRepository($this->entityManager))->findById(
            $category->getId(),
            $familyId,
        );
        if ($expenseStore === null || $expenseCategory === null) {
            throw new RuntimeException('Could not load persisted expense references.');
        }

        return [$expenseStore, $expenseCategory];
    }

    private function expense(
        FamilyId $familyId,
        ExpenseStore $store,
        ExpenseCategory $category,
        string $amount,
        string $currency,
        string $purchaseDate,
    ): Expense {
        $money = MoneyAmount::fromDecimal($amount, CurrencyCode::fromString($currency));

        return Expense::create(
            familyId: $familyId,
            authorUserId: $this->userId,
            store: $store,
            amount: $money,
            purchaseDate: $this->date($purchaseDate),
            allocations: [new ExpenseAllocation($category, $money)],
        );
    }

    private function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}

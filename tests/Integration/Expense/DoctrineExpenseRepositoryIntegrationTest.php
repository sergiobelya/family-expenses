<?php

declare(strict_types=1);

namespace App\Tests\Integration\Expense;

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
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DoctrineCategoryRepository;
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DoctrineExpenseRepository;
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DoctrineStoreRepository;
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DbalExpenseConversionRepository;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Infrastructure\Persistence\Doctrine\ExchangeRateLookupLock;
use App\Currency\Infrastructure\Persistence\Doctrine\Repository\DoctrineExchangeRateRepository;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class DoctrineExpenseRepositoryIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private EntityManagerInterface $entityManager;

    private DoctrineExpenseRepository $repository;

    private FamilyId $firstFamilyId;

    private FamilyId $secondFamilyId;

    private UserId $actorUserId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('The configured manager is not a Doctrine ORM entity manager.');
        }

        $this->entityManager = $entityManager;
        $this->repository = new DoctrineExpenseRepository($entityManager);
        $this->firstFamilyId = FamilyId::generate();
        $this->secondFamilyId = FamilyId::generate();
        $this->actorUserId = UserId::generate();

        $entityManager->persist($this->family($this->firstFamilyId, 'First family'));
        $entityManager->persist($this->family($this->secondFamilyId, 'Second family'));
        $entityManager->persist(User::create(1, id: $this->actorUserId));
        $entityManager->flush();
        $entityManager->clear();
    }

    public function testSaveAndFindByIdAndFamilyHydratesExpenseAndAllocations(): void
    {
        [$store, $category] = $this->expenseReferences($this->firstFamilyId);
        $expense = $this->expense(
            $this->firstFamilyId,
            $store,
            $category,
            '12.34',
            $this->date('2020-02-03 14:15:16'),
        );
        $allocationId = $expense->getAllocations()[0]->getId();
        $this->repository->save($expense);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $found = $this->repository->findByIdAndFamily($expense->getId(), $this->firstFamilyId);

        self::assertNotNull($found);
        self::assertTrue($expense->getId()->equals($found->getId()));
        self::assertTrue($this->firstFamilyId->equals($found->getFamilyId()));
        self::assertSame('12.34', $found->getAmount()->toDecimalString());
        self::assertSame('USD', (string) $found->getAmount()->getCurrency());
        self::assertSame('Market', $found->getStore()->getName());
        self::assertSame('2020-02-03 14:15:16', $found->getPurchaseDate()->format('Y-m-d H:i:s'));
        self::assertCount(1, $found->getAllocations());
        self::assertTrue($allocationId->equals($found->getAllocations()[0]->getId()));
        self::assertSame('Groceries', $found->getAllocations()[0]->getCategory()->getName());
        self::assertSame('12.34', $found->getAllocations()[0]->getAmount()->toDecimalString());
    }

    public function testFindByIdAndFamilyRejectsAnotherFamilyAndSoftDeletedExpenses(): void
    {
        [$store, $category] = $this->expenseReferences($this->firstFamilyId);
        $activeExpense = $this->expense(
            $this->firstFamilyId,
            $store,
            $category,
            '5.00',
            $this->date('2020-01-01 00:00:00'),
        );
        $deletedExpense = $this->expense(
            $this->firstFamilyId,
            $store,
            $category,
            '7.00',
            $this->date('2020-01-02 00:00:00'),
        );
        $deletedExpense->softDelete($this->actorUserId, $this->date('2020-01-03 00:00:00'));
        $this->repository->save($activeExpense);
        $this->repository->save($deletedExpense);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertNotNull($this->repository->findByIdAndFamily($activeExpense->getId(), $this->firstFamilyId));
        self::assertNull($this->repository->findByIdAndFamily($activeExpense->getId(), $this->secondFamilyId));
        self::assertNull($this->repository->findByIdAndFamily($deletedExpense->getId(), $this->firstFamilyId));
    }

    public function testReadOnlyProjectionsLoadCatalogOwnedStoreAndCategoryRows(): void
    {
        $catalogStore = CatalogStore::create(
            $this->firstFamilyId,
            StoreName::fromString('Market'),
            $this->actorUserId,
        );
        $catalogCategory = CatalogCategory::create($this->firstFamilyId, 'Groceries', $this->actorUserId);
        $this->entityManager->persist($catalogStore);
        $this->entityManager->persist($catalogCategory);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $store = (new DoctrineStoreRepository($this->entityManager))->findById(
            $catalogStore->getId(),
            $this->firstFamilyId,
        );
        $category = (new DoctrineCategoryRepository($this->entityManager))->findById(
            $catalogCategory->getId(),
            $this->firstFamilyId,
        );

        self::assertNotNull($store);
        self::assertNotNull($category);

        self::assertTrue($catalogStore->getId()->equals($store->getId()));
        self::assertSame('Market', $store->getName());
        self::assertTrue($this->firstFamilyId->equals($store->getFamilyId()));
        self::assertTrue($catalogCategory->getId()->equals($category->getId()));
        self::assertSame('Groceries', $category->getName());
        self::assertTrue($this->firstFamilyId->equals($category->getFamilyId()));
    }

    public function testPersistsAndReloadsConversionRateAndExchangeRateIdWithoutLoss(): void
    {
        [$store, $category] = $this->expenseReferences($this->firstFamilyId);
        $expense = $this->expense(
            $this->firstFamilyId,
            $store,
            $category,
            '20.00',
            $this->date('2020-02-03 14:15:16'),
            CurrencyCode::fromString('EUR'),
        );
        $this->repository->save($expense);
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        $exchangeRate = (new DoctrineExchangeRateRepository(
            $connection,
            new ExchangeRateLookupLock($connection),
        ))->save(ExchangeRate::create(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            rate: ExchangeRateValue::fromString('1.123456789012345678'),
            requestedRateDate: $this->date('2020-02-03'),
            rateDate: $this->date('2020-02-03'),
            publishedAt: null,
            requestedProvider: 'ecb',
            provider: 'ECB',
            retrievedAt: $this->date('2020-02-04'),
        ));
        $conversionRepository = new DbalExpenseConversionRepository($connection, $this->entityManager);
        $conversionRepository->saveNewVersion(ExpenseConversion::create(
            familyId: $this->firstFamilyId,
            expenseId: $expense->getId(),
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            exchangeRateId: $exchangeRate->getId(),
            rateUsed: ExchangeRateValue::fromString('1.123456789012345678'),
            rateDate: $this->date('2020-02-03'),
            provider: 'ECB',
            requestedProvider: 'ecb',
            providerFallbackUsed: false,
            rateType: ExpenseConversionRateType::AUTOMATIC,
            convertedAmount: MoneyAmount::fromDecimal('22.47', CurrencyCode::fromString('USD')),
            calculatedAt: $this->date('2020-02-04 12:00:00'),
        ));
        $this->entityManager->clear();

        $restored = $conversionRepository->findLatestApplicable(
            $this->firstFamilyId,
            $expense->getId(),
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
        );

        self::assertNotNull($restored);
        self::assertSame('1.123456789012345678', (string) $restored->getRateUsed());
        $restoredExchangeRateId = $restored->getExchangeRateId();
        self::assertNotNull($restoredExchangeRateId);
        self::assertTrue($exchangeRate->getId()->equals($restoredExchangeRateId));
        self::assertSame('22.47', $restored->getConvertedAmount()->toDecimalString());
    }

    public function testFindByFamilyIdReturnsActiveExpensesInDescendingPurchaseDateOrder(): void
    {
        [$store, $category] = $this->expenseReferences($this->firstFamilyId);
        $oldest = $this->expense(
            $this->firstFamilyId,
            $store,
            $category,
            '5.00',
            $this->date('2020-01-01 00:00:00'),
        );
        $newest = $this->expense(
            $this->firstFamilyId,
            $store,
            $category,
            '7.00',
            $this->date('2020-03-01 00:00:00'),
        );
        $deleted = $this->expense(
            $this->firstFamilyId,
            $store,
            $category,
            '9.00',
            $this->date('2020-02-01 00:00:00'),
        );
        $deleted->softDelete($this->actorUserId, $this->date('2020-03-02 00:00:00'));
        $this->repository->save($oldest);
        $this->repository->save($newest);
        $this->repository->save($deleted);
        $this->entityManager->flush();

        [$otherStore, $otherCategory] = $this->expenseReferences($this->secondFamilyId);
        $otherFamilyExpense = $this->expense(
            $this->secondFamilyId,
            $otherStore,
            $otherCategory,
            '11.00',
            $this->date('2020-04-01 00:00:00'),
        );
        $this->repository->save($otherFamilyExpense);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $expenses = $this->repository->findByFamilyId($this->firstFamilyId);

        self::assertSame(
            [(string) $newest->getId(), (string) $oldest->getId()],
            array_map(static fn(Expense $expense): string => (string) $expense->getId(), $expenses),
        );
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
        $store = CatalogStore::create($familyId, StoreName::fromString('Market'), $this->actorUserId);
        $category = CatalogCategory::create($familyId, 'Groceries', $this->actorUserId);
        $this->entityManager->persist($store);
        $this->entityManager->persist($category);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $expenseStore = (new DoctrineStoreRepository($this->entityManager))->findById($store->getId(), $familyId);
        $expenseCategory = (new DoctrineCategoryRepository($this->entityManager))->findById($category->getId(), $familyId);
        if ($expenseStore === null || $expenseCategory === null) {
            throw new RuntimeException('Could not load the persisted expense store and category references.');
        }

        return [$expenseStore, $expenseCategory];
    }

    private function expense(
        FamilyId $familyId,
        ExpenseStore $store,
        ExpenseCategory $category,
        string $amount,
        DateTimeImmutable $purchaseDate,
        ?CurrencyCode $currency = null,
    ): Expense {
        $moneyAmount = MoneyAmount::fromDecimal($amount, $currency ?? CurrencyCode::fromString('USD'));

        return Expense::create(
            familyId: $familyId,
            authorUserId: $this->actorUserId,
            store: $store,
            amount: $moneyAmount,
            purchaseDate: $purchaseDate,
            allocations: [new ExpenseAllocation($category, $moneyAmount)],
        );
    }

    private function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}

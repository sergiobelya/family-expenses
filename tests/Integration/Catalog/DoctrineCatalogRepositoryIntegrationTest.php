<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\Entity\StoreAlias;
use App\Catalog\Domain\ValueObject\CategoryName;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Catalog\Infrastructure\Persistence\Doctrine\Repository\DoctrineCatalogRepository;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Exception\FamilyNotFoundException;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class DoctrineCatalogRepositoryIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private EntityManagerInterface $entityManager;

    private DoctrineCatalogRepository $repository;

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
        $this->repository = new DoctrineCatalogRepository($entityManager);
        $this->firstFamilyId = FamilyId::generate();
        $this->secondFamilyId = FamilyId::generate();
        $this->actorUserId = UserId::generate();

        $entityManager->persist($this->family($this->firstFamilyId, 'First family'));
        $entityManager->persist($this->family($this->secondFamilyId, 'Second family'));
        $entityManager->flush();
        $entityManager->clear();
    }

    public function testFindStoresAreFamilyScopedAndOrdered(): void
    {
        $zuluStore = $this->store($this->firstFamilyId, 'Zulu Shop');
        $alphaStore = $this->store($this->firstFamilyId, 'Alpha Shop');
        $otherFamilyStore = $this->store($this->secondFamilyId, 'Other Shop');
        $this->saveStores($zuluStore, $alphaStore, $otherFamilyStore);

        self::assertSame(
            ['Alpha Shop', 'Zulu Shop'],
            array_map(static fn(Store $store): string => (string) $store->getName(), $this->repository->findStores($this->firstFamilyId)),
        );
    }

    public function testFindStoreByDedupeKeyHonorsFamilyAndExcludedStore(): void
    {
        $store = $this->store($this->firstFamilyId, 'Corner Shop');
        $sameNameInAnotherFamily = $this->store($this->secondFamilyId, 'Corner Shop');
        $this->saveStores($store, $sameNameInAnotherFamily);
        $dedupeKey = StoreName::fromString('Corner Shop')->getDedupeKey();

        $match = $this->repository->findStoreByDedupeKey($this->firstFamilyId, $dedupeKey);

        self::assertNotNull($match);
        self::assertTrue($match->getId()->equals($store->getId()));
        self::assertNull($this->repository->findStoreByDedupeKey($this->firstFamilyId, $dedupeKey, $store->getId()));
        self::assertNotNull($this->repository->findStoreByDedupeKey($this->secondFamilyId, $dedupeKey));
    }

    public function testFindStoreWithAliasesHydratesAliases(): void
    {
        $store = $this->store($this->firstFamilyId, 'Corner Shop');
        $store->addAlias(StoreName::fromString('Zeta Alias'), $this->actorUserId);
        $store->addAlias(StoreName::fromString('Alpha Alias'), $this->actorUserId);
        $this->saveStores($store);

        $foundStore = $this->repository->findStoreWithAliases($this->firstFamilyId, $store->getId());

        self::assertNotNull($foundStore);
        self::assertEqualsCanonicalizing(
            ['Alpha Alias', 'Zeta Alias'],
            array_map(static fn(StoreAlias $alias): string => (string) $alias->getName(), $foundStore->getAliases()),
        );
    }

    public function testAliasQueriesAreScopedToFamilyAndStoreAndHonorExclusion(): void
    {
        $store = $this->store($this->firstFamilyId, 'Corner Shop');
        $alphaAlias = $store->addAlias(StoreName::fromString('Alpha Alias'), $this->actorUserId);
        $store->addAlias(StoreName::fromString('Zeta Alias'), $this->actorUserId);
        $sameFamilyStore = $this->store($this->firstFamilyId, 'Another Shop');
        $sameFamilyAlias = $sameFamilyStore->addAlias(StoreName::fromString('Another Alias'), $this->actorUserId);
        $otherFamilyStore = $this->store($this->secondFamilyId, 'Corner Shop');
        $otherFamilyAlias = $otherFamilyStore->addAlias(StoreName::fromString('Family Alias'), $this->actorUserId);
        $this->saveStores($store, $sameFamilyStore, $otherFamilyStore);

        $aliases = $this->repository->findStoreAliases($this->firstFamilyId, $store->getId());
        self::assertSame(
            ['Alpha Alias', 'Zeta Alias'],
            array_map(static fn(StoreAlias $alias): string => (string) $alias->getName(), $aliases),
        );
        self::assertCount(0, $this->repository->findStoreAliases($this->secondFamilyId, $store->getId()));
        self::assertNotNull($this->repository->findStoreAlias($this->firstFamilyId, $store->getId(), $alphaAlias->getId()));
        self::assertNotNull($this->repository->findStoreAlias(
            $this->firstFamilyId,
            $sameFamilyStore->getId(),
            $sameFamilyAlias->getId(),
        ));
        self::assertNull($this->repository->findStoreAlias(
            $this->firstFamilyId,
            $store->getId(),
            $sameFamilyAlias->getId(),
        ));
        self::assertNull($this->repository->findStoreAlias($this->secondFamilyId, $store->getId(), $alphaAlias->getId()));
        self::assertNotNull($this->repository->findStoreAlias(
            $this->secondFamilyId,
            $otherFamilyStore->getId(),
            $otherFamilyAlias->getId(),
        ));

        $dedupeKey = StoreName::fromString('Alpha Alias')->getDedupeKey();
        $aliasMatch = $this->repository->findStoreAliasByDedupeKey($this->firstFamilyId, $dedupeKey);
        self::assertNotNull($aliasMatch);
        self::assertTrue($aliasMatch->getId()->equals($alphaAlias->getId()));
        self::assertNull($this->repository->findStoreAliasByDedupeKey(
            $this->firstFamilyId,
            $dedupeKey,
            $alphaAlias->getId(),
        ));
        self::assertNull($this->repository->findStoreAliasByDedupeKey(
            $this->firstFamilyId,
            StoreName::fromString('Family Alias')->getDedupeKey(),
        ));
    }

    public function testFindCategoriesAreFamilyScopedAndOrdered(): void
    {
        $zuluCategory = $this->category($this->firstFamilyId, 'Zulu');
        $alphaCategory = $this->category($this->firstFamilyId, 'Alpha');
        $otherFamilyCategory = $this->category($this->secondFamilyId, 'Other');
        $this->saveCategories($zuluCategory, $alphaCategory, $otherFamilyCategory);

        self::assertSame(
            ['Alpha', 'Zulu'],
            array_map(static fn(Category $category): string => (string) $category->getName(), $this->repository->findCategories($this->firstFamilyId)),
        );
    }

    public function testFindCategoryByDedupeKeyHonorsFamilyAndExcludedCategory(): void
    {
        $category = $this->category($this->firstFamilyId, 'Groceries');
        $sameNameInAnotherFamily = $this->category($this->secondFamilyId, 'Groceries');
        $this->saveCategories($category, $sameNameInAnotherFamily);
        $dedupeKey = CategoryName::fromString('Groceries')->getDedupeKey();

        $match = $this->repository->findCategoryByDedupeKey($this->firstFamilyId, $dedupeKey);

        self::assertNotNull($match);
        self::assertTrue($match->getId()->equals($category->getId()));
        self::assertNull($this->repository->findCategoryByDedupeKey($this->firstFamilyId, $dedupeKey, $category->getId()));
        self::assertNotNull($this->repository->findCategoryByDedupeKey($this->secondFamilyId, $dedupeKey));
    }

    public function testCategoryUsageAsStoreDefaultIsFamilyScoped(): void
    {
        $category = $this->category($this->firstFamilyId, 'Groceries');
        $unusedCategory = $this->category($this->firstFamilyId, 'Utilities');
        $store = $this->store($this->firstFamilyId, 'Market');
        $store->setDefaultCategory($category->getId(), $this->actorUserId);
        $this->saveCategories($category, $unusedCategory);
        $this->saveStores($store);

        self::assertTrue($this->repository->isCategoryUsedAsStoreDefault($this->firstFamilyId, $category->getId()));
        self::assertFalse($this->repository->isCategoryUsedAsStoreDefault($this->secondFamilyId, $category->getId()));
        self::assertFalse($this->repository->isCategoryUsedAsStoreDefault($this->firstFamilyId, $unusedCategory->getId()));
    }

    public function testRemoveStoreAlsoRemovesItsAliases(): void
    {
        $store = $this->store($this->firstFamilyId, 'Market');
        $store->addAlias(StoreName::fromString('Local Market'), $this->actorUserId);
        $this->saveStores($store);
        $storedStore = $this->repository->findStore($this->firstFamilyId, $store->getId());
        self::assertNotNull($storedStore);
        self::assertNotEmpty($storedStore->getAliases());

        $this->repository->removeStore($storedStore);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertNull($this->repository->findStore($this->firstFamilyId, $store->getId()));
        self::assertNull($this->repository->findStoreAliasByDedupeKey(
            $this->firstFamilyId,
            StoreName::fromString('Local Market')->getDedupeKey(),
        ));
    }

    public function testLockFamilyFindsExistingFamilyAndRejectsMissingFamily(): void
    {
        $connection = $this->entityManager->getConnection();
        $otherConnection = $this->database()->connection();
        $connection->beginTransaction();

        try {
            $this->repository->lockFamily($this->firstFamilyId);

            try {
                $otherConnection->executeQuery(
                    'SELECT id FROM families WHERE id = CAST(:id AS UUID) FOR NO KEY UPDATE NOWAIT',
                    ['id' => (string) $this->firstFamilyId],
                )->fetchOne();
                self::fail('A second connection must wait for the family lock.');
            } catch (DriverException $exception) {
                self::assertSame('55P03', $exception->getSQLState());
            }
        } finally {
            $connection->commit();
        }

        $otherConnection->executeQuery(
            'SELECT id FROM families WHERE id = CAST(:id AS UUID) FOR NO KEY UPDATE NOWAIT',
            ['id' => (string) $this->firstFamilyId],
        )->fetchOne();

        $missingFamilyId = FamilyId::generate();

        try {
            $this->repository->lockFamily($missingFamilyId);
            self::fail('Locking a missing family must fail.');
        } catch (FamilyNotFoundException $exception) {
            self::assertSame((string) $missingFamilyId, $exception->familyId);
        }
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

    private function store(FamilyId $familyId, string $name): Store
    {
        return Store::create($familyId, StoreName::fromString($name), $this->actorUserId);
    }

    private function category(FamilyId $familyId, string $name): Category
    {
        return Category::create($familyId, $name, $this->actorUserId);
    }

    private function saveStores(Store ...$stores): void
    {
        foreach ($stores as $store) {
            $this->repository->saveStore($store);
        }

        $this->flushAndClear();
    }

    private function saveCategories(Category ...$categories): void
    {
        foreach ($categories as $category) {
            $this->repository->saveCategory($category);
        }

        $this->flushAndClear();
    }

    private function flushAndClear(): void
    {
        $this->entityManager->flush();
        $this->entityManager->clear();
    }
}

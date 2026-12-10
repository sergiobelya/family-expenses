<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Catalog\Infrastructure\Persistence\Doctrine\Search\PgTrgmCatalogSearch;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Entity\Family;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class PgTrgmCatalogSearchIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private EntityManagerInterface $entityManager;

    private PgTrgmCatalogSearch $search;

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
        $this->search = new PgTrgmCatalogSearch($entityManager);
        $this->firstFamilyId = FamilyId::generate();
        $this->secondFamilyId = FamilyId::generate();
        $this->actorUserId = UserId::generate();

        $entityManager->persist($this->family($this->firstFamilyId, 'First family'));
        $entityManager->persist($this->family($this->secondFamilyId, 'Second family'));
        $entityManager->flush();
        $entityManager->clear();
    }

    public function testStoresMatchNamesAndAliasesBySimilarityWithinFamily(): void
    {
        $aliasMatch = $this->store($this->firstFamilyId, 'Downtown Shop');
        $aliasMatch->addAlias(StoreName::fromString('Corner Market'), $this->actorUserId);
        $nearMatch = $this->store($this->firstFamilyId, 'Corner Markit');
        $unrelatedStore = $this->store($this->firstFamilyId, 'Pharmacy');
        $otherFamilyMatch = $this->store($this->secondFamilyId, 'Corner Market');
        $this->saveStores($aliasMatch, $nearMatch, $unrelatedStore, $otherFamilyMatch);

        $stores = $this->search->stores($this->firstFamilyId, ' CORNER   MARKET! ');

        self::assertSame(
            [(string) $aliasMatch->getId(), (string) $nearMatch->getId()],
            array_map(static fn(Store $store): string => (string) $store->getId(), $stores),
        );
    }

    public function testCategoriesReturnFuzzyMatchesInSimilarityOrderWithinFamily(): void
    {
        $exactMatch = $this->category($this->firstFamilyId, 'Fresh Produce');
        $nearMatch = $this->category($this->firstFamilyId, 'Fresh Products');
        $unrelatedCategory = $this->category($this->firstFamilyId, 'Hardware');
        $otherFamilyMatch = $this->category($this->secondFamilyId, 'Fresh Produce');
        $this->saveCategories($exactMatch, $nearMatch, $unrelatedCategory, $otherFamilyMatch);

        $categories = $this->search->categories($this->firstFamilyId, 'Fresh Produce');

        self::assertSame(
            [(string) $exactMatch->getId(), (string) $nearMatch->getId()],
            array_map(static fn(Category $category): string => (string) $category->getId(), $categories),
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
            $this->entityManager->persist($store);
        }

        $this->flushAndClear();
    }

    private function saveCategories(Category ...$categories): void
    {
        foreach ($categories as $category) {
            $this->entityManager->persist($category);
        }

        $this->flushAndClear();
    }

    private function flushAndClear(): void
    {
        $this->entityManager->flush();
        $this->entityManager->clear();
    }
}

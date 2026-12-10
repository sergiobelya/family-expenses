<?php

namespace App\Tests\Unit\Catalog\Application\Query;

use App\Catalog\Application\CatalogAccess;
use App\Catalog\Application\FamilyCatalogLockInterface;
use App\Catalog\Application\Query\FindCategoryNameConflictHandler;
use App\Catalog\Application\Query\FindCategoryNameConflictQuery;
use App\Catalog\Application\Query\FindStoreNameConflictHandler;
use App\Catalog\Application\Query\FindStoreNameConflictQuery;
use App\Catalog\Application\Query\GetCategoryHandler;
use App\Catalog\Application\Query\GetCategoryQuery;
use App\Catalog\Application\Query\GetStoreAliasHandler;
use App\Catalog\Application\Query\GetStoreAliasQuery;
use App\Catalog\Application\Query\ListStoreAliasesHandler;
use App\Catalog\Application\Query\ListStoreAliasesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\Entity\StoreAlias;
use App\Catalog\Domain\Repository\CategoryCatalogRepositoryInterface;
use App\Catalog\Domain\Repository\StoreCatalogRepositoryInterface;
use App\Catalog\Domain\ValueObject\CategoryName;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use PHPUnit\Framework\TestCase;

final class CatalogReadQueryHandlerTest extends TestCase
{
    public function testGetCategoryRejectsNonMemberBeforeReadingRepository(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $membership = $this->createMock(FamilyMembershipInterface::class);
        $membership->expects(self::once())
            ->method('isMember')
            ->with($familyId, $userId)
            ->willReturn(false);
        $repository = $this->createMock(CategoryCatalogRepositoryInterface::class);
        $repository->expects(self::never())->method('findCategory');
        $handler = new GetCategoryHandler(
            $repository,
            new CatalogAccess($membership, $this->createMock(FamilyCatalogLockInterface::class)),
        );

        $this->expectException(NotFamilyMemberException::class);
        $handler(new GetCategoryQuery($familyId, $userId, CategoryId::generate()));
    }

    public function testGetCategoryReturnsFamilyScopedCategoryForMember(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $category = Category::create($familyId, 'Groceries', $userId);
        $repository = $this->createMock(CategoryCatalogRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findCategory')
            ->with($familyId, $category->getId())
            ->willReturn($category);
        $handler = new GetCategoryHandler(
            $repository,
            $this->createAccess($familyId, $userId, true),
        );

        self::assertSame($category, $handler(new GetCategoryQuery($familyId, $userId, $category->getId())));
    }

    public function testFindStoreNameConflictChecksAliasesAfterCanonicalNames(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $store = Store::create($familyId, StoreName::fromString('Corner Shop'), $userId);
        $alias = StoreAlias::create($familyId, $store, StoreName::fromString('Corner'));
        $repository = $this->createMock(StoreCatalogRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findStoreByDedupeKey')
            ->with($familyId, StoreName::fromString('Corner')->getDedupeKey(), null)
            ->willReturn(null);
        $repository->expects(self::once())
            ->method('findStoreAliasByDedupeKey')
            ->with($familyId, StoreName::fromString('Corner')->getDedupeKey(), null)
            ->willReturn($alias);
        $handler = new FindStoreNameConflictHandler(
            $repository,
            $this->createAccess($familyId, $userId, true),
        );

        $conflict = $handler(new FindStoreNameConflictQuery($familyId, $userId, 'Corner'));

        self::assertNotNull($conflict);
        self::assertSame('Corner', $conflict->name);
        self::assertSame($store->getId(), $conflict->storeId);
    }

    public function testFindCategoryNameConflictPassesExcludedCategoryToRepository(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $category = Category::create($familyId, 'Groceries', $userId);
        $repository = $this->createMock(CategoryCatalogRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findCategoryByDedupeKey')
            ->with($familyId, CategoryName::fromString('groceries')->getDedupeKey(), $category->getId())
            ->willReturn($category);
        $handler = new FindCategoryNameConflictHandler(
            $repository,
            $this->createAccess($familyId, $userId, true),
        );

        $conflict = $handler(new FindCategoryNameConflictQuery(
            $familyId,
            $userId,
            'groceries',
            $category->getId(),
        ));

        self::assertNotNull($conflict);
        self::assertSame('Groceries', $conflict->name);
        self::assertSame($category->getId(), $conflict->categoryId);
    }

    public function testAliasQueriesRequireMembershipAndUseFamilyAndStoreScope(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $store = Store::create($familyId, StoreName::fromString('Shop'), $userId);
        $alias = StoreAlias::create($familyId, $store, StoreName::fromString('Corner'));
        $repository = $this->createMock(StoreCatalogRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findStoreAliases')
            ->with($familyId, $store->getId())
            ->willReturn([$alias]);
        $repository->expects(self::once())
            ->method('findStoreAlias')
            ->with($familyId, $store->getId(), $alias->getId())
            ->willReturn($alias);
        $listHandler = new ListStoreAliasesHandler(
            $repository,
            $this->createAccess($familyId, $userId, true),
        );
        $getHandler = new GetStoreAliasHandler(
            $repository,
            $this->createAccess($familyId, $userId, true),
        );

        self::assertSame([$alias], $listHandler(new ListStoreAliasesQuery($familyId, $userId, $store->getId())));
        self::assertSame(
            $alias,
            $getHandler(new GetStoreAliasQuery($familyId, $userId, $store->getId(), $alias->getId())),
        );
    }

    private function createAccess(FamilyId $familyId, UserId $userId, bool $isMember): CatalogAccess
    {
        $membership = $this->createMock(FamilyMembershipInterface::class);
        $membership->expects(self::once())
            ->method('isMember')
            ->with($familyId, $userId)
            ->willReturn($isMember);

        return new CatalogAccess($membership, $this->createMock(FamilyCatalogLockInterface::class));
    }
}

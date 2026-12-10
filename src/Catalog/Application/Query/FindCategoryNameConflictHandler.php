<?php

namespace App\Catalog\Application\Query;

use App\Catalog\Application\CatalogAccess;
use App\Catalog\Domain\Repository\CategoryCatalogRepositoryInterface;
use App\Catalog\Domain\ValueObject\CategoryName;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class FindCategoryNameConflictHandler
{
    public function __construct(
        private CategoryCatalogRepositoryInterface $catalog,
        private CatalogAccess $access,
    ) {}

    public function __invoke(FindCategoryNameConflictQuery $query): ?CategoryNameConflict
    {
        $this->access->assertMember($query->familyId, $query->requestedByUserId);
        $dedupeKey = CategoryName::fromString($query->name)->getDedupeKey();
        $category = $this->catalog->findCategoryByDedupeKey(
            $query->familyId,
            $dedupeKey,
            $query->excludeCategoryId,
        );

        return $category === null
            ? null
            : new CategoryNameConflict((string) $category->getName(), $category->getId());
    }
}

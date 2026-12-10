<?php

namespace App\Catalog\Application\Query;

use App\Catalog\Application\CatalogAccess;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Repository\CategoryCatalogRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetCategoryHandler
{
    public function __construct(
        private CategoryCatalogRepositoryInterface $catalog,
        private CatalogAccess $access,
    ) {}

    public function __invoke(GetCategoryQuery $query): ?Category
    {
        $this->access->assertMember($query->familyId, $query->requestedByUserId);

        return $this->catalog->findCategory($query->familyId, $query->categoryId);
    }
}

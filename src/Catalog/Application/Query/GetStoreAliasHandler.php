<?php

namespace App\Catalog\Application\Query;

use App\Catalog\Application\CatalogAccess;
use App\Catalog\Domain\Entity\StoreAlias;
use App\Catalog\Domain\Repository\StoreCatalogRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetStoreAliasHandler
{
    public function __construct(
        private StoreCatalogRepositoryInterface $catalog,
        private CatalogAccess $access,
    ) {}

    public function __invoke(GetStoreAliasQuery $query): ?StoreAlias
    {
        $this->access->assertMember($query->familyId, $query->requestedByUserId);

        return $this->catalog->findStoreAlias($query->familyId, $query->storeId, $query->aliasId);
    }
}

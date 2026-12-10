<?php

namespace App\Catalog\Application\Query;

use App\Catalog\Application\CatalogAccess;
use App\Catalog\Domain\Repository\StoreCatalogRepositoryInterface;
use App\Catalog\Domain\ValueObject\StoreName;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class FindStoreNameConflictHandler
{
    public function __construct(
        private StoreCatalogRepositoryInterface $catalog,
        private CatalogAccess $access,
    ) {}

    public function __invoke(FindStoreNameConflictQuery $query): ?StoreNameConflict
    {
        $this->access->assertMember($query->familyId, $query->requestedByUserId);
        $dedupeKey = StoreName::fromString($query->name)->getDedupeKey();
        $store = $this->catalog->findStoreByDedupeKey($query->familyId, $dedupeKey, $query->excludeStoreId);
        if ($store !== null) {
            return new StoreNameConflict((string) $store->getName(), $store->getId());
        }

        $alias = $this->catalog->findStoreAliasByDedupeKey(
            $query->familyId,
            $dedupeKey,
            $query->excludeAliasId,
        );

        return $alias === null
            ? null
            : new StoreNameConflict((string) $alias->getName(), $alias->getStoreId());
    }
}

<?php

namespace App\Catalog\Application\Query;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreAliasId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;

final readonly class FindStoreNameConflictQuery
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public string $name,
        public ?StoreId $excludeStoreId = null,
        public ?StoreAliasId $excludeAliasId = null,
    ) {}
}

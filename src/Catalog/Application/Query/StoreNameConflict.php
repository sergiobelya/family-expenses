<?php

namespace App\Catalog\Application\Query;

use App\Core\Domain\ValueObject\StoreId;

final readonly class StoreNameConflict
{
    public function __construct(
        public string $name,
        public StoreId $storeId,
    ) {}
}

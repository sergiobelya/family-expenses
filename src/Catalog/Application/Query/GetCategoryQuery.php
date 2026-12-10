<?php

namespace App\Catalog\Application\Query;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

final readonly class GetCategoryQuery
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public CategoryId $categoryId,
    ) {}
}

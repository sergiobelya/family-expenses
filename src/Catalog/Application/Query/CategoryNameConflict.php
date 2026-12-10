<?php

namespace App\Catalog\Application\Query;

use App\Core\Domain\ValueObject\CategoryId;

final readonly class CategoryNameConflict
{
    public function __construct(
        public string $name,
        public CategoryId $categoryId,
    ) {}
}

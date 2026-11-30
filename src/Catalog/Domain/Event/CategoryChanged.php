<?php

namespace App\Catalog\Domain\Event;

readonly class CategoryChanged extends CatalogEntityChanged
{
    #[\Override]
    protected function entityType(): string
    {
        return 'category';
    }
}

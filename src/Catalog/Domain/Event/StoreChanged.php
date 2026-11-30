<?php

namespace App\Catalog\Domain\Event;

readonly class StoreChanged extends CatalogEntityChanged
{
    #[\Override]
    protected function entityType(): string
    {
        return 'store';
    }
}

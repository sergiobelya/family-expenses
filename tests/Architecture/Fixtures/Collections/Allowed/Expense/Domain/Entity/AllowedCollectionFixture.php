<?php

namespace App\Tests\Architecture\Fixtures\Collections\Allowed\Expense\Domain\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

final class AllowedCollectionFixture
{
    /** @var Collection<int, object> */
    private Collection $items;

    public function __construct()
    {
        $this->items = new ArrayCollection();
    }

    /** @return object[] */
    public function items(): array
    {
        return $this->items->toArray();
    }
}

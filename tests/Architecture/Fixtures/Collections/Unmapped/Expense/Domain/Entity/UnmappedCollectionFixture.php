<?php

namespace App\Tests\Architecture\Fixtures\Collections\Unmapped\Expense\Domain\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

final class UnmappedCollectionFixture
{
    /** @var Collection<int, object> */
    private Collection $items;

    /** @var ArrayCollection<int, object> */
    private ArrayCollection $otherItems;

    public function __construct()
    {
        $this->items = new ArrayCollection();
        $this->otherItems = new ArrayCollection();
    }

    /** @return object[] */
    public function items(): array
    {
        return $this->items->toArray();
    }

    /** @return object[] */
    public function otherItems(): array
    {
        return $this->otherItems->toArray();
    }
}

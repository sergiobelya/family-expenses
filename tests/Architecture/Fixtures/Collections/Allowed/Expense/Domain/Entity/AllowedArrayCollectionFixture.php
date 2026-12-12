<?php

namespace App\Tests\Architecture\Fixtures\Collections\Allowed\Expense\Domain\Entity;

use Doctrine\Common\Collections\ArrayCollection;

final class AllowedArrayCollectionFixture
{
    /** @var ArrayCollection<int, object> */
    private ArrayCollection $items;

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

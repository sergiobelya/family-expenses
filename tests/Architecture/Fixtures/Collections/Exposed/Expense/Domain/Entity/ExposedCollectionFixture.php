<?php

namespace App\Tests\Architecture\Fixtures\Collections\Exposed\Expense\Domain\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

class ExposedCollectionFixture
{
    /** @var Collection<int, object> */
    public Collection $publicItems;

    /** @var ArrayCollection<int, object> */
    protected ArrayCollection $protectedItems;

    public function __construct()
    {
        $this->publicItems = new ArrayCollection();
        $this->protectedItems = new ArrayCollection();
    }

    /** @return Collection<int, object> */
    public function items(): Collection
    {
        return $this->publicItems;
    }

    /** @return object[] */
    public function protectedItems(): array
    {
        return $this->protectedItems->toArray();
    }

    /** @param ArrayCollection<int, object> $items */
    public function replaceItems(ArrayCollection $items): void
    {
        $this->acceptItems($items);
    }

    /** @param ArrayCollection<int, object> $items */
    protected function acceptItems(ArrayCollection $items): void
    {
        $this->protectedItems = $items;
    }
}

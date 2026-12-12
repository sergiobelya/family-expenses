<?php

namespace App\Tests\Architecture\Fixtures\Rules\Presentation\Fixture;

use App\Tests\Architecture\Fixtures\Rules\Catalog\Domain\Repository\StoreCatalogRepositoryInterface;

final class CatalogRepositoryConsumerFixture
{
    public function __construct(private StoreCatalogRepositoryInterface $repository) {}

    public function repository(): StoreCatalogRepositoryInterface
    {
        return $this->repository;
    }
}
